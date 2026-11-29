<?php

declare(strict_types=1);

use App\Auth\JoueurAuthentifiable;
use App\Models\Inventaire;
use App\Models\Objet;
use App\Partie\Marche\PhaseMarche;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\GabaritQueteSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\TuileSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * Phase marché (doc 04 §5, contrat docs/contrat-api.md) — au hub uniquement.
 * La phase vit en cache serveur : paniers par joueur, total projeté sur la
 * bourse commune (M3), application ATOMIQUE quand tous ont confirmé, avec
 * tous les garde-fous (or, stock, possession des ventes, capacité de sac).
 */

beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null]);

    $this->seed([ClasseHerosSeeder::class, ObjetSeeder::class,
        MonstreSeeder::class, TuileSeeder::class, GabaritQueteSeeder::class, PiegeSeeder::class]);
});

/** Ligne d'inventaire au sac d'un héros (objet du catalogue, par nom). */
function donnerObjet(int $personnageId, string $nomObjet, string $emplacement = 'sac', int $quantite = 1): Inventaire
{
    return Inventaire::create([
        'personnage_id' => $personnageId,
        'objet_id' => Objet::where('nom', $nomObjet)->firstOrFail()->id,
        'emplacement' => $emplacement,
        'quantite' => $quantite,
    ]);
}

it('ouvre la phase au hub : profil bourg par défaut, TOUTES les raretés (jamais d\'unique), stocks et prix du catalogue', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $reponse = $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // ⚠ `cite` et non `bourg` depuis le 2026-09-12 : un marchand UNIQUE est
    // forcé, qui vend tout au prix normal (René). Le profil demandé est ignoré
    // volontairement — voir `PhaseMarche::ouvrir()`.
    $reponse->assertJsonPath('profil', 'cite')
        ->assertJsonPath('or_courant', 1000)
        ->assertJsonPath('total_projete', 1000);

    expect((float) $reponse->json('multiplicateur'))->toBe(1.0);

    $inventaire = collect($reponse->json('inventaire'));

    // René, 2026-09-11, en partie réelle : « change le marchand pour toujours
    // tout pouvoir acheter » — tombé sur un bourg sans la moindre armure
    // sérieuse (Cotte de mailles / Armure de plates sont `rare`). Les QUATRE
    // profils vendent désormais toutes les raretés — jamais d'`unique`
    // (butin de quête seulement, inchangé).
    expect($inventaire->pluck('rarete')->unique()->sort()->values()->all())
        ->toBe(['commun', 'peu_commun', 'rare']);

    // Prix = prix_base × 1,0 ; stocks playtest inchangés : commun illimité,
    // peu_commun 3, rare 1 — élargir QUI vend le rare ne change pas COMBIEN
    // il en vend (décision distincte, doc 04 §4 : « rare, souvent 1 »).
    $epee = $inventaire->firstWhere('nom', 'Épée courte');
    $rapiere = $inventaire->firstWhere('nom', 'Rapière');
    $platesArmor = $inventaire->firstWhere('nom', 'Armure de plates');
    expect($epee['prix'])->toBe(150)
        ->and($epee['stock'])->toBeNull()
        ->and($rapiere['prix'])->toBe(250)
        ->and($rapiere['stock'])->toBe(3)
        ->and($platesArmor)->not->toBeNull()
        ->and($platesArmor['stock'])->toBe(1);

    // Panier vide initialisé pour chaque joueur membre.
    $reponse->assertJsonPath('paniers.0.joueur_id', $alice->id)
        ->assertJsonPath('paniers.0.confirme', false);

    // Déjà ouverte → 422 ; GET rend le même état.
    $this->postJson('/api/groupes/table-1/marche')->assertStatus(422);
    $this->getJson('/api/groupes/table-1/marche')->assertOk()->assertJsonPath('profil', 'cite');
});

it('une armure RARE est achetable en VILLAGE comme en CITÉ, et le multiplicateur du lieu s\'applique toujours', function () {
    // Cas précis signalé par René, 2026-09-11 : tombé sur un bourg sans la
    // moindre armure sérieuse. Armure de plates (rare, prix_base 850) doit
    // désormais apparaître dans TOUS les profils — le multiplicateur restant
    // la seule chose que le lieu change encore (village ×1,2, cité ×1,0 :
    // René n'a pas demandé de le retirer).
    $alice = connecterJoueur('alice');

    $village = creerGroupe('table-village');
    creerHeros($alice, $village, 'Albrecht', 1);
    $repVillage = $this->postJson('/api/groupes/table-village/marche', ['profil' => 'village'])->assertCreated();
    $platesVillage = collect($repVillage->json('inventaire'))->firstWhere('nom', 'Armure de plates');

    expect($platesVillage)->not->toBeNull()
        ->and($platesVillage['rarete'])->toBe('rare')
        // ⚠ Prix NORMAL partout depuis le 2026-09-12 : les multiplicateurs de
        // lieu sont à 1.0 en attendant la négociation, qui leur redonnera un
        // sens. 850 × 1,0.
        ->and($platesVillage['prix'])->toBe(850)
        ->and($platesVillage['stock'])->toBe(1); // stock inchangé : question distincte du profil

    $cite = creerGroupe('table-cite');
    creerHeros($alice, $cite, 'Roland', 1);
    $repCite = $this->postJson('/api/groupes/table-cite/marche', ['profil' => 'cite'])->assertCreated();
    $platesCite = collect($repCite->json('inventaire'))->firstWhere('nom', 'Armure de plates');

    expect($platesCite)->not->toBeNull()
        ->and($platesCite['rarete'])->toBe('rare')
        ->and($platesCite['prix'])->toBe(850); // 850 × 1,0

    // La Dague (commune) confirme que le multiplicateur joue aussi sur le
    // bas de l'échelle des prix, pas seulement sur les pièces rares.
    // ⚠ Prix NORMAL : 25 × 1,0 (marchand unique forcé depuis le 2026-09-12).
    expect(collect($repVillage->json('inventaire'))->firstWhere('nom', 'Dague')['prix'])->toBe(25);
});

it('refuse d\'ouvrir le marché pendant une quête (hub uniquement)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();

    $this->postJson('/api/groupes/table-1/marche')->assertStatus(422);
});

it('calcule le total projeté en direct sur l\'ensemble des paniers (achats + reventes à 50 %)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    $heroAlice = creerHeros($alice, $groupe, 'Albrecht', 1);

    $bob = JoueurAuthentifiable::create(['pseudo' => 'bob', 'identifiant' => 'bob', 'mot_de_passe' => 'secret']);
    $heroBob = creerHeros($bob, $groupe, 'Brunhilde', 2);
    $dague = donnerObjet($heroBob->id, 'Dague');

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // Alice achète une épée courte (150) et 2 potions de sang de serpent (2 × 50) — la
    // Potion de soin, retirée de l'étal le 2026-10-16 (prix non sourcé), n'y figure plus.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [
            ['objet_id' => Objet::where('nom', 'Épée courte')->first()->id],
            ['objet_id' => Objet::where('nom', 'Potion de sang de serpent')->first()->id, 'quantite' => 2],
        ],
        'ventes' => [],
    ])->assertOk()->assertJsonPath('total_projete', 1000 - 250);

    // Bob revend sa dague : 50 % du prix marchand courant (M1) = 25 ÷ 2 = 12.
    $this->actingAs($bob, 'joueur');
    $etat = $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [],
        'ventes' => [['inventaire_id' => $dague->id]],
    ])->assertOk()->json();

    expect($etat['total_projete'])->toBe(1000 - 250 + 12)
        ->and($etat['or_courant'])->toBe(1000);

    // Panier consolidé : chaque ligne est étiquetée de son joueur.
    $paniers = collect($etat['paniers'])->keyBy('joueur_id');
    expect($paniers[$alice->id]['achats'])->toHaveCount(2)
        ->and($paniers[$alice->id]['achats'][0]['personnage_id'])->toBe($heroAlice->id)
        ->and($paniers[$bob->id]['ventes'][0]['nom'])->toBe('Dague')
        ->and($paniers[$bob->id]['ventes'][0]['prix_revente'])->toBe(12); // dague officielle : 25 po

    // Modifier son panier annule SA confirmation (et seulement la sienne).
    $this->postJson('/api/groupes/table-1/marche/confirmation')->assertOk()->assertJsonPath('applique', null);
    $maj = $this->putJson('/api/groupes/table-1/marche/panier', ['achats' => [], 'ventes' => []])
        ->assertOk()->json();
    expect(collect($maj['paniers'])->firstWhere('joueur_id', $bob->id)['confirme'])->toBeFalse();
});

it('refuse la vente d\'un objet que le joueur ne possède pas', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $bob = JoueurAuthentifiable::create(['pseudo' => 'bob', 'identifiant' => 'bob', 'mot_de_passe' => 'secret']);
    $heroBob = creerHeros($bob, $groupe, 'Brunhilde', 2);
    $dagueDeBob = donnerObjet($heroBob->id, 'Dague');

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // Alice tente de vendre la dague de Bob → 422.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [],
        'ventes' => [['inventaire_id' => $dagueDeBob->id]],
    ])->assertStatus(422);

    expect($dagueDeBob->fresh())->not->toBeNull();
});

it('refuse un achat hors profil (un ARTEFACT, jamais en vente) ou au-delà du stock', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 5000]);
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated(); // bourg

    // ⚠ Depuis le 2026-09-11, la RARETÉ ne ferme plus aucun profil (René :
    // « change le marchand pour toujours tout pouvoir acheter ») — la Hache
    // de bataille (rare, 450) est désormais bien à l'étal d'un bourg. Seul un
    // objet `unique` (butin de quête) reste hors profil, dans tous les cas.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Fléau des Orques')->first()->id]],
        'ventes' => [],
    ])->assertStatus(422);

    // Rapière : peu commune, stock 3 — en demander 4 dépasse la boutique.
    // (La Hachette, peu commune tant qu'elle valait 250, est passée COMMUNE à
    // 200 avec sa carte officielle : son stock est désormais illimité.)
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Rapière')->first()->id, 'quantite' => 4]],
        'ventes' => [],
    ])->assertStatus(422);

    // La Hache de bataille (rare), elle, s'achète bien — c'est le point même
    // du correctif.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Hache de bataille')->first()->id]],
        'ventes' => [],
    ])->assertOk();
});

it('refuse la finalisation si la bourse commune ne couvre pas le total (total projeté < 0)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 100]);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Épée courte')->first()->id]],
        'ventes' => [],
    ])->assertOk()->assertJsonPath('total_projete', -50);

    // Seul membre → sa confirmation déclencherait l'application : refusée.
    $this->postJson('/api/groupes/table-1/marche/confirmation')->assertStatus(422);

    // Rien n'est appliqué, la phase reste ouverte (panier à corriger).
    expect($groupe->fresh()->or)->toBe(100)
        ->and(Inventaire::where('personnage_id', $hero->id)->exists())->toBeFalse();
    $this->getJson('/api/groupes/table-1/marche')->assertOk();
});

it('refuse la finalisation si le sac d\'un personnage déborde (capacité = PV Body max ÷ 2 + bonus de classe)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 5000]);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1); // barbare : ⌈8 ÷ 2⌉ + 0 = 4 places

    // Sac déjà bien rempli : 3 objets.
    donnerObjet($hero->id, 'Bâton');
    donnerObjet($hero->id, 'Casque');
    donnerObjet($hero->id, 'Bouclier');

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // 2 dagues de plus = 5 objets au sac pour 4 places → 422 à l'application.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Dague')->first()->id, 'quantite' => 2]],
        'ventes' => [],
    ])->assertOk();

    $this->postJson('/api/groupes/table-1/marche/confirmation')->assertStatus(422);

    expect($groupe->fresh()->or)->toBe(5000)
        ->and(Inventaire::where('personnage_id', $hero->id)->count())->toBe(3);

    // Les consommables ne comptent pas dans le sac : 2 potions passent.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [
            ['objet_id' => Objet::where('nom', 'Dague')->first()->id], // 4ᵉ et dernière place
            ['objet_id' => Objet::where('nom', 'Potion de sang de serpent')->first()->id, 'quantite' => 2],
        ],
        'ventes' => [],
    ])->assertOk();

    $this->postJson('/api/groupes/table-1/marche/confirmation')->assertOk()->assertJsonPath('applique', true);
});

it('refuse la finalisation quand les paniers cumulés dépassent le stock de la boutique', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 5000]);
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $bob = JoueurAuthentifiable::create(['pseudo' => 'bob', 'identifiant' => 'bob', 'mot_de_passe' => 'secret']);
    creerHeros($bob, $groupe, 'Brunhilde', 2);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // 2 rapières chacun : légal panier par panier (stock 3), pas en cumulé (4).
    // ⚠ La Hachette ne convient plus : sa carte officielle la rend COMMUNE, et
    // le commun est en stock illimité.
    $lance = Objet::where('nom', 'Rapière')->first();

    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => $lance->id, 'quantite' => 2]], 'ventes' => [],
    ])->assertOk();
    $this->postJson('/api/groupes/table-1/marche/confirmation')->assertOk();

    $this->actingAs($bob, 'joueur');
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => $lance->id, 'quantite' => 2]], 'ventes' => [],
    ])->assertOk();
    $this->postJson('/api/groupes/table-1/marche/confirmation')->assertStatus(422);

    expect($groupe->fresh()->or)->toBe(5000)
        ->and(Inventaire::count())->toBe(0);
});

it('finalise atomiquement quand tous les joueurs ont confirmé', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    $heroAlice = creerHeros($alice, $groupe, 'Albrecht', 1);

    $bob = JoueurAuthentifiable::create(['pseudo' => 'bob', 'identifiant' => 'bob', 'mot_de_passe' => 'secret']);
    $heroBob = creerHeros($bob, $groupe, 'Brunhilde', 2);
    $dague = donnerObjet($heroBob->id, 'Dague');

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // Alice : épée courte (150, vers le sac) + 2 potions de sang de serpent (100, consommables).
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [
            ['objet_id' => Objet::where('nom', 'Épée courte')->first()->id],
            ['objet_id' => Objet::where('nom', 'Potion de sang de serpent')->first()->id, 'quantite' => 2],
        ],
        'ventes' => [],
    ])->assertOk();

    // Première confirmation : rien n'est appliqué tant que Bob n'a pas confirmé.
    $this->postJson('/api/groupes/table-1/marche/confirmation')
        ->assertOk()->assertJsonPath('applique', null);
    expect($groupe->fresh()->or)->toBe(1000);

    // Bob vend sa dague et confirme → application atomique + clôture.
    // ⚠ La revente suit le prix de la CARTE : la dague officielle vaut 25 po,
    // pas 150 — elle ne rapporte donc plus que 12 au lieu de 75.
    $this->actingAs($bob, 'joueur');
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [],
        'ventes' => [['inventaire_id' => $dague->id]],
    ])->assertOk();

    $this->postJson('/api/groupes/table-1/marche/confirmation')
        ->assertOk()->assertJsonPath('applique', true);

    // Or débité/crédité sur la bourse commune : 1000 − 250 + 12.
    expect($groupe->fresh()->or)->toBe(762);

    // Achats rangés : l'épée au SAC d'Albrecht, les potions empilées hors sac.
    $sac = Inventaire::where('personnage_id', $heroAlice->id)->get();
    $epee = $sac->firstWhere('emplacement', 'sac');
    $potions = $sac->firstWhere('emplacement', 'consommable');
    expect($epee->objet->nom)->toBe('Épée courte')
        ->and($potions->objet->nom)->toBe('Potion de sang de serpent')
        ->and($potions->quantite)->toBe(2);

    // La vente a retiré la ligne de l'inventaire de Brunhilde.
    expect($dague->fresh())->toBeNull();

    // Phase close (journalisée) : GET → 404, plus rien à confirmer.
    $this->getJson('/api/groupes/table-1/marche')->assertOk()->assertJsonPath('marche', null);
    expect($groupe->evenements()->where('type', 'systeme')->get()
        ->contains(fn ($e) => ($e->payload['action'] ?? null) === 'marche_finalise'))->toBeTrue();
});

it('annule la phase sans rien appliquer', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Épée courte')->first()->id]],
        'ventes' => [],
    ])->assertOk();

    $this->deleteJson('/api/groupes/table-1/marche')->assertNoContent();

    expect($groupe->fresh()->or)->toBe(1000)
        ->and(Inventaire::where('personnage_id', $hero->id)->exists())->toBeFalse();
    $this->getJson('/api/groupes/table-1/marche')->assertOk()->assertJsonPath('marche', null);
});

it('n\'expose aucun ARTEFACT à l\'étal ni à la revente, et refuse de le vendre', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    $artefact = donnerObjet($hero->id, 'Lame des Esprits');
    $dague = donnerObjet($hero->id, 'Dague');

    $reponse = $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // Ni à l'achat (aucun profil ne stocke d'unique)…
    expect(collect($reponse->json('inventaire'))->pluck('rarete')->unique())->not->toContain('unique');

    // …ni dans la liste vendable du panier : proposer un bouton qui échoue
    // serait un piège.
    $vendables = collect($reponse->json('paniers.0.inventaire'));
    expect($vendables->pluck('nom'))->toContain('Dague')
        ->and($vendables->pluck('nom'))->not->toContain('Lame des Esprits');

    // Et le refus est côté MOTEUR, pas seulement côté affichage.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [],
        'ventes' => [['inventaire_id' => $artefact->id]],
    ])->assertStatus(422)->assertJsonValidationErrors('ventes');

    expect(Inventaire::whereKey($artefact->id)->exists())->toBeTrue();
});

it('expose le tag de maîtrise de chaque pièce de l\'étal, et les maîtrises du héros via /moi', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    $magicien = creerHeros($alice, $groupe, 'Aldric', 1, ['classe' => 'magicien']);
    // ⚠ Un BARBARE accompagne le magicien : depuis le 2026-08-18 l'étal ne
    // présente plus ce qu'AUCUN membre du groupe ne pourrait porter, et un
    // magicien seul ne verrait donc ni épée courte ni casque. Le badge, lui,
    // sert toujours — il dit à CE joueur ce que SON héros ne maîtrise pas.
    creerHeros($alice, $groupe, 'Krogar', 2, ['classe' => 'barbare']);

    $etal = collect($this->postJson('/api/groupes/table-1/marche')->assertCreated()->json('inventaire'));

    // L'étal porte la maîtrise requise : c'est elle qui pilote le badge.
    expect($etal->firstWhere('nom', 'Épée courte')['tag_equipement'])->toBe('arme_courante')
        ->and($etal->firstWhere('nom', 'Dague')['tag_equipement'])->toBe('arme_legere')
        ->and($etal->firstWhere('nom', 'Casque')['tag_equipement'])->toBe('armure_legere');

    // /moi rend les maîtrises du héros — MÊME source que le contrôle d'équipement.
    $perso = collect($this->getJson('/api/moi')->assertOk()->json('joueur.personnages'))
        ->firstWhere('id', $magicien->id);

    // Le magicien porte les armes légères, les armes d'érudit (canne) et les
    // protections arcaniques (brassards, cape) — les seules pièces défensives
    // que les cartes lui RÉSERVENT. Aucune armure ordinaire.
    expect($perso['equipement']['maitrises'])
        // ⚠ `arme_magicien` s'ajoute le 2026-09-03 : le *Bâton du Magicien*
        // (carte officielle) est « used only by the wizard », et le magicien ne
        // portait que `arme_legere` — que trois autres classes ont aussi. Lui
        // donner le bâton par ce tag-là l'aurait ouvert à tout le monde.
        // Lot E4 (2026-11-28) : `livre_lanceur` s'ajoute — le Tome du sorcier (*Prophecy of Telor* p. 6) se lit par les lanceurs seuls.
        ->toBe(['arme_legere', 'armure_magicien', 'arme_magicien', 'talisman_magicien', 'talisman_elfe_magicien', 'livre_lanceur']);

    // Le badge se déduit des deux : l'épée est hors de portée du magicien…
    expect(in_array($etal->firstWhere('nom', 'Épée courte')['tag_equipement'], $perso['equipement']['maitrises'], true))->toBeFalse()
        // …sa dague, non.
        ->and(in_array($etal->firstWhere('nom', 'Dague')['tag_equipement'], $perso['equipement']['maitrises'], true))->toBeTrue();

    // L'achat reste LIBRE : on peut acheter pour un compagnon (le don existe).
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => $etal->firstWhere('nom', 'Épée courte')['objet_id'], 'quantite' => 1]],
        'ventes' => [],
    ])->assertOk();
});

it('refuse de se déclarer prêt avec un panier NON CONFIRMÉ', function () {
    // Défaut trouvé en partie réelle le 2026-08-17 : le barbare a cru qu'on lui
    // avait pris 200 po. Vérification faite, aucun or n'avait bougé —
    // l'application est atomique — mais ses ACHATS avaient disparu en silence,
    // la quête ayant démarré et emporté la phase de marché avec elle.
    //
    // ⚠ On refuse à CE joueur, pas au groupe : bloquer le départ pour tout le
    // monde referait le piège du vote de sortie, un seul joueur distrait pouvant
    // enfermer les autres.
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);
    $groupe->update(['or' => 1000]);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Épée courte')->first()->id]],
        'ventes' => [],
    ])->assertOk();

    // Panier posé mais NON confirmé : le départ est refusé, avec la raison.
    $this->postJson('/api/groupes/table-1/pret', ['personnage_id' => $hero->id, 'pret' => true])
        ->assertStatus(422)
        ->assertJsonValidationErrors('pret');

    // Confirmé, le départ passe.
    $this->postJson('/api/groupes/table-1/marche/confirmation')->assertOk();
    $this->postJson('/api/groupes/table-1/pret', ['personnage_id' => $hero->id, 'pret' => true])
        ->assertOk();
});

it('referme la phase de marché quand la quête démarre, et le journalise', function () {
    // La phase vivait dans le cache sans que personne ne la referme : elle
    // expirait seule six heures plus tard. Un effet automatique que rien
    // n'annonce est injouable.
    $this->seed([MonstreSeeder::class, TuileSeeder::class,
        GabaritQueteSeeder::class, PiegeSeeder::class, MobilierSeeder::class]);

    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();
    expect(Cache::has(PhaseMarche::cle($groupe->id)))->toBeTrue();

    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();

    expect(Cache::has(PhaseMarche::cle($groupe->id)))->toBeFalse()
        ->and($groupe->evenements()->where('type', 'systeme')->get()
            ->contains(fn ($e) => ($e->payload['action'] ?? null) === 'marche_ferme_par_quete'))->toBeTrue();
});

it('retire de l\'étal ce qu\'AUCUN membre du groupe ne peut utiliser', function () {
    // Décision de René (2026-08-18) : la règle du butin de mobilier s'applique
    // aussi à la boutique. Trois potions sont réservées au Barbare, deux à
    // l'Elfe ; un groupe qui n'en compte aucun ne devrait pas se les voir
    // proposer à l'achat.
    //
    // ⚠ Cela ne referme PAS l'achat pour autrui : on filtre sur l'UNION des
    // maîtrises de tous les membres actifs. Une potion de barbare reste en rayon
    // dès qu'un barbare est dans le groupe, quel que soit le joueur qui paie.
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 5000]);
    creerHeros($alice, $groupe, 'Aldric', 1, ['classe' => 'magicien']);

    $noms = fn () => collect($this->postJson('/api/groupes/table-1/marche')
        ->assertCreated()->json('inventaire'))->pluck('nom');

    $sansBarbare = $noms();

    expect($sansBarbare)->not->toContain('Potion de rage guerrière')
        ->and($sansBarbare)->not->toContain('Potion de peau de givre')
        // …mais tout ce qui n'exige aucune maîtrise reste en rayon (la Potion de soin, elle,
        // est hors étal depuis le 2026-10-16 : prix non sourcé).
        ->and($sansBarbare)->toContain('Potion de sang de serpent');

    // Un barbare rejoint le groupe : sa potion revient à l'étal.
    $this->deleteJson('/api/groupes/table-1/marche')->assertNoContent();
    creerHeros($alice, $groupe, 'Krogar', 2, ['classe' => 'barbare']);

    expect($noms())->toContain('Potion de rage guerrière');
});

it('FORCE un marchand unique qui vend tout au prix normal, quel que soit le profil demandé', function () {
    // ⚠ René, 2026-09-12 : « pour l'instant force l'utilisation d'un marchand
    // qui vend tout au prix normal ; si on intègre la négociation on regardera
    // pour différents types de marchands ». Le profil demandé — par le MJ IA ou
    // par la requête — est IGNORÉ volontairement. Ce test existe pour que
    // l'ignorer reste un CHOIX : sans lui, un futur passage rebrancherait le
    // paramètre en croyant réparer un bug.
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Krogar', 1, ['classe' => 'barbare']);

    foreach (['village', 'bourg', 'cite', 'marche_noir'] as $demande) {
        Illuminate\Support\Facades\Cache::flush();
        $etat = app(App\Partie\Marche\PhaseMarche::class)->ouvrir($groupe->fresh(), $demande);

        expect($etat['multiplicateur'])->toBe(1.0, "profil « {$demande} » : le prix doit rester normal");

        $raretes = collect($etat['inventaire'])->pluck('rarete')->unique()->sort()->values()->all();

        // Une pièce RARE doit être en rayon, quel que soit le profil demandé —
        // c'est exactement ce qui manquait (aucune armure sérieuse hors cité,
        // la rareté se déduisant du prix).
        // ⚠ `toContain` de Pest prend N valeurs ATTENDUES, pas un message :
        // passer une explication en 2ᵉ argument la cherche dans le tableau.
        expect($raretes)->toContain('rare');
        expect(collect($etat['inventaire'])->pluck('nom')->all())->toContain('Armure de plates');
    }
});

// ---------------------------------------------------------------------------
// Cartes de trésor SANS PRIX (`effet.hors_marche`, René 2026-10-16 :
// « On ne peut pas vendre les potions qu'on trouve dans les trésors »).
// ---------------------------------------------------------------------------

/** Les trois potions que la carte de trésor n'imprime à aucun prix. */
function potionsTresorSansPrixMarche(): array
{
    return ["Potion d'héroïsme", 'Potion de force', 'Potion de défense'];
}

it('n\'expose à l\'étal que les potions à prix SOURCÉ : les trois cartes de trésor sans prix en sont retirées', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $noms = collect($this->postJson('/api/groupes/table-1/marche')->assertCreated()->json('inventaire'))->pluck('nom');

    foreach (potionsTresorSansPrixMarche() as $nom) {
        expect($noms)->not->toContain($nom);
    }

    // Une potion à prix sourcé reste en vente : la Potion de guérison (500 po,
    // potions.pdf) — la même carte que la Potion of Healing de l'extension —, la
    // Potion de sang de serpent (50 po) et la Potion de résistance au feu (300 po),
    // deux cartes de l'Alchemist's Shop de leurs boîtes (reference/18 §3).
    expect($noms)->toContain('Potion de guérison')
        ->and($noms)->toContain('Potion de sang de serpent')
        ->and($noms)->toContain('Potion de résistance au feu');
});

it('refuse d\'ACHETER une carte de trésor sans prix : 422, comme un objet hors étal', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => Objet::where('nom', 'Potion de force')->firstOrFail()->id]],
        'ventes' => [],
    ])->assertStatus(422)->assertJsonValidationErrors('achats');
});

it('refuse, à la CONFIRMATION, l\'achat d\'une carte de trésor sans prix venu d\'une phase ouverte AVANT son retrait', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // La phase a été ouverte avant le déploiement : son cache garde la potion
    // dans le panier d'Alice. C'est l'application qui doit la refuser.
    $potion = Objet::where('nom', 'Potion de force')->firstOrFail();
    $phase = Cache::get(PhaseMarche::cle($groupe->id));
    $phase['paniers'][(string) $alice->id]['achats'] = [[
        'objet_id' => $potion->id,
        'nom' => $potion->nom,
        'quantite' => 1,
        'prix_unitaire' => 150,
        'total' => 150,
        'personnage_id' => $hero->id,
    ]];
    Cache::put(PhaseMarche::cle($groupe->id), $phase, now()->addMinutes(60));

    $this->postJson('/api/groupes/table-1/marche/confirmation')
        ->assertStatus(422)
        ->assertJsonValidationErrors('achats');

    expect($groupe->fresh()->or)->toBe(1000)
        ->and(Inventaire::where('personnage_id', $hero->id)->where('objet_id', $potion->id)->exists())->toBeFalse();
});

it('ne propose pas à la REVENTE une carte de trésor sans prix, et la refuse côté moteur : elle reste au sac', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    $potion = donnerObjet($hero->id, 'Potion de défense', 'consommable');

    $reponse = $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    // Absente de la liste vendable du panier, comme un artefact : pas de bouton
    // qui échoue.
    expect(collect($reponse->json('paniers.0.inventaire'))->pluck('nom'))->not->toContain('Potion de défense');

    // Et le refus est dans le MOTEUR, pas seulement dans l'affichage.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [],
        'ventes' => [['inventaire_id' => $potion->id]],
    ])->assertStatus(422)->assertJsonValidationErrors('ventes');

    expect(Inventaire::whereKey($potion->id)->exists())->toBeTrue();
});

it('la Potion de soin, prix NON SOURCÉ, est hors étal : ni achetée, ni revendue — la Potion de guérison, sourcée, reste en vente', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $groupe->update(['or' => 1000]);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);

    // Possédée AVANT l'ouverture de l'étal (comme une trouvaille de fouille) : la liste
    // vendable du panier est bâtie à l'ouverture.
    $possedee = donnerObjet($hero->id, 'Potion de soin', 'consommable');
    $potionSoin = Objet::where('nom', 'Potion de soin')->firstOrFail();

    $reponse = $this->postJson('/api/groupes/table-1/marche')->assertCreated();

    expect(collect($reponse->json('inventaire'))->pluck('nom'))->not->toContain('Potion de soin')
        ->and(collect($reponse->json('inventaire'))->pluck('nom'))->toContain('Potion de guérison')
        ->and(collect($reponse->json('paniers.0.inventaire'))->pluck('nom'))->not->toContain('Potion de soin');

    // Achat refusé par le moteur (422), comme un objet hors étal.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [['objet_id' => $potionSoin->id]],
        'ventes' => [],
    ])->assertStatus(422)->assertJsonValidationErrors('achats');

    // Revente refusée par le moteur : elle reste au sac.
    $this->putJson('/api/groupes/table-1/marche/panier', [
        'achats' => [],
        'ventes' => [['inventaire_id' => $possedee->id]],
    ])->assertStatus(422)->assertJsonValidationErrors('ventes');

    expect(Inventaire::whereKey($possedee->id)->exists())->toBeTrue();
});

it('les quatre profils donnent le MÊME étal, sans carte de trésor sans prix (règle « un seul marchand »)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Krogar', 1, ['classe' => 'barbare']);

    $etals = [];

    foreach (['village', 'bourg', 'cite', 'marche_noir'] as $demande) {
        Illuminate\Support\Facades\Cache::flush();
        $etal = collect(app(App\Partie\Marche\PhaseMarche::class)->ouvrir($groupe->fresh(), $demande)['inventaire']);

        $etals[$demande] = $etal->map(fn (array $ligne) => [$ligne['nom'], $ligne['prix'], $ligne['stock']])->values()->all();

        foreach (potionsTresorSansPrixMarche() as $nom) {
            expect(in_array($nom, $etal->pluck('nom')->all(), true))->toBe(false, "profil « {$demande} » : {$nom} ne doit pas être à l'étal");
        }
    }

    expect($etals['bourg'])->toEqual($etals['village'])
        ->and($etals['cite'])->toEqual($etals['bourg'])
        ->and($etals['marche_noir'])->toEqual($etals['cite']);
});
