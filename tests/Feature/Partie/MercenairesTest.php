<?php

declare(strict_types=1);

use App\Models\EtatPersonnageQuete;
use App\Models\Mercenaire;
use App\Models\Quete;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\CompetenceSeeder;
use Database\Seeders\ConditionSeeder;
use Database\Seeders\GabaritQueteSeeder;
use Database\Seeders\MercenaireSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\SortDreadSeeder;
use Database\Seeders\SortSeeder;
use Database\Seeders\TuileSeeder;
use Illuminate\Support\Facades\Http;

/*
 * Alliés — mercenaires + compagnon animal (Phase 2, 3.5) : recrutement au hub
 * sur la bourse commune, instanciation au démarrage de quête, consommation en
 * fin de quête. Depuis le 2026-10-04 (chantier 3a, « un allié est TOUJOURS
 * joué par son joueur »), il n'y a plus de phase alliée dédiée : l'allié joue
 * DANS le tour du héros qui le contrôle (`recruteur_personnage_id`), juste
 * après lui, via un second menu sur SA MANETTE — voir
 * `tests/Feature/Partie/AllieJoueParSonJoueurTest.php` pour ce mécanisme en
 * détail (créneaux, destinations, contrôleur tombé) et
 * `tests/Feature/Partie/MissionSecourirTest.php` pour la mission « secourir ».
 */

beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null]);

    $this->seed([
        ClasseHerosSeeder::class, CompetenceSeeder::class, ConditionSeeder::class,
        SortSeeder::class, ObjetSeeder::class,
        MonstreSeeder::class, MercenaireSeeder::class, SortDreadSeeder::class,
        TuileSeeder::class, GabaritQueteSeeder::class, PiegeSeeder::class,
    ]);
});

it('expose le catalogue recrutable via GET /mercenaires', function () {
    connecterJoueur('alice');

    $catalogue = $this->getJson('/api/mercenaires')->assertOk()->json('mercenaires');

    // ⚠ Le Squelette Hearthkin (First Light, lot C) partage ce catalogue
    // sans jamais y figurer — `octroi_seul`, voir `MercenaireController::catalogue()`.
    expect($catalogue)->toHaveCount(Mercenaire::where('octroi_seul', false)->count());
    $premier = $catalogue[0];
    // Trié par prix croissant + bloc de stats complet.
    expect($premier['prix'])->toBeLessThanOrEqual($catalogue[count($catalogue) - 1]['prix']);
    foreach (['id', 'nom', 'type', 'prix', 'deplacement', 'attaque', 'portee', 'defense', 'pv_body', 'animal', 'description'] as $cle) {
        expect($premier)->toHaveKey($cle);
    }
});

it('expose les alliés recrutés au hub dans EtatGroupe.groupe.mercenaires', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);

    $groupe->refresh();
    $mercos = $this->getJson('/api/groupes/table-1/etat')->assertOk()->json('groupe.mercenaires');

    expect($mercos)->toHaveCount(1)
        ->and($mercos[0]['nom'])->toBe('Fauchard')
        ->and($mercos[0]['animal'])->toBeFalse()
        ->and($mercos[0])->toHaveKeys(['id', 'mercenaire_id', 'type', 'pv_body', 'pv_body_max']);
});

it('recrute un mercenaire au hub en débitant la bourse commune', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $hallebardier = Mercenaire::where('nom', 'Fauchard')->firstOrFail();

    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $hallebardier->id])
        ->assertStatus(201)
        ->assertJsonPath('recrue.nom', 'Fauchard')
        ->assertJsonPath('or', 500 - (int) $hallebardier->prix);

    expect($groupe->fresh()->mercenaires()->count())->toBe(1)
        ->and((int) $groupe->fresh()->or)->toBe(500 - (int) $hallebardier->prix);
});

it('refuse le recrutement hors du hub', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);
    $groupe->update(['or' => 500, 'phase' => 'quete']);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();

    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])
        ->assertStatus(422);

    expect($groupe->fresh()->mercenaires()->count())->toBe(0);
});

it('refuse le recrutement si l\'or est insuffisant', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);
    $groupe->update(['or' => 10]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();

    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])
        ->assertStatus(422);

    expect((int) $groupe->fresh()->or)->toBe(10);
});

it('n\'autorise qu\'un seul compagnon animal par groupe', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 1000]);

    $loup = Mercenaire::where('animal', true)->firstOrFail();

    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $loup->id])->assertStatus(201);
    // Deuxième animal refusé.
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $loup->id])->assertStatus(422);

    expect($groupe->fresh()->mercenaires()->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Statut de GARDIEN et plafond de 4 mercenaires PAR HÉROS (chantier 1c,
// Wizards of Morcar, livret G1504 p. 8-9, René 2026-10-06) — pour TOUS les
// groupes, pas seulement le thème `wizards_of_morcar`.
// ---------------------------------------------------------------------------

it('refuse tout recrutement avant que le groupe ne soit GARDIEN (2 quêtes achevées)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);
    $groupe->update(['or' => 500]);

    expect($groupe->estGardien())->toBeFalse();

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])
        ->assertStatus(422);

    expect($groupe->fresh()->mercenaires()->count())->toBe(0)
        ->and((int) $groupe->fresh()->or)->toBe(500); // rien débité sur un refus
});

it('débloque le recrutement une fois 2 quêtes ACHEVÉES, et le publie au hub (groupe.gardien)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    creerHeros($alice, $groupe, 'Albrecht', 1);
    $groupe->update(['or' => 500]);

    // UNE seule quête terminée : toujours pas Gardien (il en faut deux).
    rendreGardien($groupe, 1);
    expect($groupe->fresh()->estGardien())->toBeFalse();
    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(422);

    // La DEUXIÈME quête achevée débloque.
    rendreGardien($groupe, 1);
    expect($groupe->fresh()->estGardien())->toBeTrue();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);

    $hub = app(App\Partie\EtatGroupe::class)->payload($groupe->fresh());
    expect($hub['groupe']['gardien'])->toBeTrue();
});

it('plafonne à 4 mercenaires PAR HÉROS recruteur (le 5ᵉ est refusé)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $albrecht = creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 10000]);

    $merc = Mercenaire::where('nom', 'Éclaireur')->firstOrFail(); // le moins cher, pas un animal

    foreach (range(1, 4) as $_) {
        $this->postJson('/api/groupes/table-1/mercenaires', [
            'mercenaire_id' => $merc->id, 'personnage_id' => $albrecht->id,
        ])->assertStatus(201);
    }

    // Le CINQUIÈME, pour le MÊME héros, est refusé.
    $this->postJson('/api/groupes/table-1/mercenaires', [
        'mercenaire_id' => $merc->id, 'personnage_id' => $albrecht->id,
    ])->assertStatus(422);

    expect($groupe->fresh()->mercenaires()->where('recruteur_personnage_id', $albrecht->id)->count())->toBe(4);
});

it('un cinquième mercenaire reste possible pour un AUTRE héros (le plafond est PAR recruteur)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $albrecht = creerHeros($alice, $groupe, 'Albrecht', 1);
    $branwen = creerHeros($alice, $groupe, 'Branwen', 2);
    rendreGardien($groupe);
    $groupe->update(['or' => 10000]);

    $merc = Mercenaire::where('nom', 'Éclaireur')->firstOrFail();

    foreach (range(1, 4) as $_) {
        $this->postJson('/api/groupes/table-1/mercenaires', [
            'mercenaire_id' => $merc->id, 'personnage_id' => $albrecht->id,
        ])->assertStatus(201);
    }

    $this->postJson('/api/groupes/table-1/mercenaires', [
        'mercenaire_id' => $merc->id, 'personnage_id' => $branwen->id,
    ])->assertStatus(201);

    expect($groupe->fresh()->mercenaires()->count())->toBe(5);
});

it('une campagne EN COURS garde ses mercenaires déjà recrutés AVANT ce chantier, même sans statut de Gardien', function () {
    // Repli écrit (brief, décision 2 du chantier 1c) : la garde ne porte QUE
    // sur un NOUVEAU recrutement — un mercenaire déjà en base (recruté par
    // une version antérieure du code, ou simplement créé directement comme
    // ici) n'est jamais retiré rétroactivement.
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe();
    $albrecht = creerHeros($alice, $groupe, 'Albrecht', 1);
    $groupe->update(['or' => 500]);

    expect($groupe->estGardien())->toBeFalse();

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    App\Models\GroupeMercenaire::create([
        'groupe_id' => $groupe->id, 'mercenaire_id' => $merc->id,
        'recruteur_personnage_id' => $albrecht->id, 'pv_body' => $merc->pv_body, 'etat' => 'actif',
    ]);

    // Toujours là après un hub re-publié : rien ne le purge au seul motif
    // que le groupe n'est pas (encore) Gardien.
    $hub = app(App\Partie\EtatGroupe::class)->payload($groupe->fresh());
    expect(collect($hub['groupe']['mercenaires'])->pluck('nom')->all())->toBe(['Fauchard']);
});

it('instancie l\'allié au démarrage de quête et l\'expose dans l\'état', function () {
    $alice = connecterJoueur('alice');
    // nb_quetes_total=20 : les 2 quêtes fictives de rendreGardien() comptent
    // dans la numérotation d'arc (`DemarreurQuete::$positionArc`) — sans
    // marge, la VRAIE quête démarrée ensuite tomberait sur un jalon
    // sous-boss/boss_final et changerait de budget de rencontre sans rapport
    // avec ce test.
    $groupe = creerGroupe('table-1', 20);
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);

    oublierQuetesFictivesDeGardien($groupe);
    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();

    $allie = $groupe->fresh()->mercenaires()->first();
    expect($allie->position_x)->not->toBeNull()
        ->and($allie->etat)->toBe('actif');

    // L'allié figure dans les entités de l'état partagé avec le type « allie ».
    $etat = $this->getJson('/api/groupes/table-1/etat')->assertOk()->json();
    $allieEntite = collect($etat['entites'])->firstWhere('type', 'allie');
    expect($allieEntite)->not->toBeNull()
        ->and($allieEntite['nom'])->toBe('Fauchard');
});

it('remet à zéro le tour d\'un allié qui a survécu à la quête précédente (René, 2026-11-13)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe('table-1', 20);
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);

    // L'état qu'une quête précédente laisse : il avait joué son dernier round, à une case de l'ancienne carte.
    $groupe->fresh()->mercenaires()->first()->update([
        'a_joue' => true, 'a_deplace' => true, 'a_agi' => true, 'position_x' => 99, 'position_y' => 99,
    ]);

    oublierQuetesFictivesDeGardien($groupe);
    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();

    $allie = $groupe->fresh()->mercenaires()->first();
    expect($allie->a_joue)->toBeFalse()
        ->and($allie->a_deplace)->toBeFalse()
        ->and($allie->a_agi)->toBeFalse()
        ->and([(int) $allie->position_x, (int) $allie->position_y])->not->toBe([99, 99]);
});

it('un allié sans case de départ prend la case libre la plus proche de son héros (René, 2026-11-13)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe('table-1', 20);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);

    // Assez d'alliés pour dépasser les cases de départ de la carte (8) : posés à la main, la route de recrutement
    // plafonne à 4 par héros. Tous gardent l'état d'une quête précédente.
    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    for ($i = 0; $i < 9; $i++) {
        App\Models\GroupeMercenaire::create([
            'groupe_id' => $groupe->id, 'mercenaire_id' => $merc->id, 'recruteur_personnage_id' => $hero->id,
            'pv_body' => (int) $merc->pv_body, 'etat' => 'actif', 'a_joue' => true, 'position_x' => 99, 'position_y' => 99,
        ]);
    }

    oublierQuetesFictivesDeGardien($groupe);
    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();

    $quete = Quete::findOrFail($groupe->fresh()->quete_courante_id);
    $spawns = collect((array) $quete->carte->grille['spawn_heros'])->map(fn ($c) => "{$c['x']},{$c['y']}");
    $allies = $groupe->fresh()->mercenaires()->orderBy('id')->get();
    $etat = $quete->etatsPersonnages()->firstOrFail();
    $positions = $allies->map(fn ($a) => "{$a->position_x},{$a->position_y}");

    expect($spawns->count())->toBeLessThan(1 + $allies->count(), 'la carte doit manquer de cases pour que le test ait un sens')
        ->and($allies->every(fn ($a) => $a->a_joue === false && $a->position_x !== null))->toBeTrue()
        ->and($positions->unique()->count())->toBe($allies->count(), 'une case, une figure')
        ->and($positions->contains("{$etat->position_x},{$etat->position_y}"))->toBeFalse('jamais sur la case du héros')
        ->and($positions->contains('99,99'))->toBeFalse();

    // Les alliés en surplus (hors cases de départ) sont au plus près du héros, dans ce que la marche atteint.
    // (La grille les compte comme occupées, donc on mesure à vol d'oiseau, et on vérifie qu'elles sont des cases de sol.)
    $cases = (array) $quete->carte->grille['cases'];
    $surplus = $allies->filter(fn ($a) => ! $spawns->contains("{$a->position_x},{$a->position_y}"));
    expect($surplus)->toHaveCount(1 + $allies->count() - $spawns->count());
    foreach ($surplus as $a) {
        expect(abs($a->position_x - $etat->position_x) + abs($a->position_y - $etat->position_y))->toBeLessThanOrEqual(6)
            ->and($cases[$a->position_y][$a->position_x] ?? null)->toBe('s');
    }
});

it('joue l\'allié dans le tour de son joueur : un menu propose d\'attaquer un monstre adjacent', function () {
    // Chantier 3a (2026-10-04, René : « un allié est TOUJOURS joué par son
    // joueur ») — remplace l'ancienne phase alliée automatique. Le héros
    // termine son tour ('attendre'), et c'est alors SA MANETTE qui reçoit le
    // second menu, celui de l'allié qu'il contrôle.
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe('table-1', 20);
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);

    oublierQuetesFictivesDeGardien($groupe);
    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();
    $quete = Quete::findOrFail($groupe->fresh()->quete_courante_id);

    $allie = $groupe->fresh()->mercenaires()->first();
    // Recruté par Albrecht, le seul héros du groupe (défaut du contrôleur).
    expect($allie->recruteur_personnage_id)->not->toBeNull();
    $ax = (int) $allie->position_x;
    $ay = (int) $allie->position_y;

    // Un seul monstre, révélé, placé au contact de l'allié.
    $quete->instancesMonstres()->update(['revele' => true]);
    $instance = $quete->instancesMonstres()->orderBy('id')->firstOrFail();
    $quete->instancesMonstres()->whereKeyNot($instance->id)->update(['etat' => 'vaincu']);
    $contact = caseAdjacenteLibre($quete, $ax, $ay);
    $instance->update(['position_x' => $contact['x'], 'position_y' => $contact['y'], 'revele' => true]);

    // Dés généreux (peu importe les dégâts) : on vérifie que l'allié AGIT.
    desFiges(array_fill(0, 80, 4));

    // Le héros termine son tour : la phase des monstres n'est PAS encore
    // ouverte, l'allié n'a pas encore joué (chantier 3a).
    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);

    // Le menu de l'allié est désormais en cache sur LA MÊME manette
    // (queue sync en test) : rattrapage.
    $menu = $this->getJson('/api/groupes/table-1/menu')->assertOk()->json();
    expect($menu['allie_id'])->toBe($allie->id)
        ->and(collect($menu['menu']['options'])->pluck('id')->all())->toContain('attaquer_allie');

    $reponse = $this->postJson('/api/groupes/table-1/choix', [
        'option_id' => 'attaquer_allie',
        'parametres' => ['cible_id' => $instance->id, 'cible_type' => 'monstre'],
    ])->assertStatus(202);

    expect($reponse->json('resultat.type'))->toBe('attaque_allie')
        ->and($reponse->json('resultat.allie_id'))->toBe($allie->id);
});

/**
 * Termine le tour de l'allié EN ATTENTE sur la manette du groupe 'table-1' —
 * la case par défaut d'une suite qui veut juste atteindre la phase des
 * monstres sans exercer le déplacement/l'attaque de l'allié lui-même.
 */
function terminerTourAllie(): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre_allie']);
}

it('restaure le mercenaire payé à la reprise après un TPK, qui PERSISTE déjà avant (chantier 1c)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe('table-1', 20);
    $hero = creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);

    oublierQuetesFictivesDeGardien($groupe);
    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();
    $quete = Quete::findOrFail($groupe->fresh()->quete_courante_id);
    expect($groupe->fresh()->mercenaires()->count())->toBe(1); // instancié au démarrage

    // TPK déterministe : héros à 1 PV, un monstre TRÈS résistant au contact
    // DU HÉROS (jamais attaqué par l'allié, qui attend) — il tue le héros au
    // tour des monstres, l'allié n'est jamais visé.
    $hero->update(['pv_body' => 1]);
    $etat = EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $hero->id)->firstOrFail();
    $contact = caseAdjacenteLibre($quete, (int) $etat->position_x, (int) $etat->position_y);
    $quete->instancesMonstres()->update(['etat' => 'vaincu']);
    $quete->instancesMonstres()->orderBy('id')->firstOrFail()->update([
        'etat' => 'actif', 'revele' => true, 'pv_body' => 15,
        'position_x' => $contact['x'], 'position_y' => $contact['y'],
    ]);

    desFiges(array_fill(0, 80, 1)); // crânes partout : le monstre touche, rien n'est paré
    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);
    // L'allié joue dans le tour d'Albrecht (chantier 3a) : la phase des
    // monstres — et le TPK qu'elle scelle — n'arrive qu'après son tour.
    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre_allie'])->assertStatus(202);

    // Quête échouée, retour au hub — l'allié SURVIVANT (jamais attaqué)
    // PERSISTE désormais (chantier 1c, 2026-10-06) : plus de purge
    // inconditionnelle à l'échec, seuls les captifs/les morts le seraient.
    expect($quete->fresh()->etat)->toBe('echouee')
        ->and($groupe->fresh()->phase)->toBe('hub')
        ->and($groupe->fresh()->mercenaires()->count())->toBe(1);

    // Reprise (snapshot debut_quete) : le même mercenaire revient (delete +
    // réinsertion à l'identique, id conservé) — pas de doublon.
    $this->postJson('/api/groupes/table-1/reprise')->assertOk();

    $recrues = $groupe->fresh()->mercenaires()->with('mercenaire')->get();
    expect($recrues)->toHaveCount(1)
        ->and($recrues->first()->mercenaire->nom)->toBe('Fauchard')
        ->and($recrues->first()->etat)->toBe('actif');
});

it('le mercenaire RECRUTÉ survivant PERSISTE à la victoire, et l\'entretien est prélevé (chantier 1c)', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe('table-1', 20);
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);
    $orApresRecrutement = (int) $groupe->fresh()->or; // 500 - prix du Fauchard

    oublierQuetesFictivesDeGardien($groupe);
    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();
    $quete = Quete::findOrFail($groupe->fresh()->quete_courante_id);
    // Butin à ZÉRO : sans ça, `terminerQuete()` crédite l'or du gabarit
    // AVANT l'entretien, et le calcul ci-dessous ne serait plus prévisible.
    $quete->gabarit->update(['structure' => [...(array) $quete->gabarit->structure, 'butin' => ['or_base' => 0]]]);

    expect($groupe->fresh()->mercenaires()->count())->toBe(1);

    // Victoire : tous les monstres vaincus, le héros termine son tour.
    $quete->instancesMonstres()->update(['etat' => 'vaincu']);
    desFiges(array_fill(0, 20, 4));
    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);

    // Le donjon est nettoyé mais la quête reste ouverte : le groupe vote la
    // sortie quand il a fini de fouiller.
    $resultat = acheverLaQuete($groupe);

    // Le mercenaire SURVIVANT persiste (plus de purge en fin de quête) et
    // son entretien (10 po) vient d'être prélevé sur la bourse commune.
    expect($groupe->fresh()->phase)->toBe('hub')
        ->and($groupe->fresh()->mercenaires()->count())->toBe(1)
        ->and((int) $groupe->fresh()->or)->toBe($orApresRecrutement - 10);

    expect($resultat['mercenaires_entretien']['cout_total'])->toBe(10)
        ->and(collect($resultat['mercenaires_entretien']['payes'])->pluck('nom')->all())->toBe(['Fauchard'])
        ->and($resultat['mercenaires_entretien']['partis'])->toBe([]);

    // Et republié au hub suivant (EtatGroupe, contrat).
    $hub = app(App\Partie\EtatGroupe::class)->payload($groupe->fresh());
    expect($hub['groupe']['mercenaires_entretien']['cout_total'])->toBe(10);
});

it('un mercenaire NON PAYÉ (bourse à 0) quitte le groupe à la fin de la quête', function () {
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe('table-1', 20);
    creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 75]); // juste le prix du Fauchard, rien pour l'entretien

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    $this->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);
    expect((int) $groupe->fresh()->or)->toBe(0);

    oublierQuetesFictivesDeGardien($groupe);
    $this->postJson('/api/groupes/table-1/quetes')->assertCreated();
    $quete = Quete::findOrFail($groupe->fresh()->quete_courante_id);
    // Butin à ZÉRO : sans ça, le pot pourrait remonter au-dessus de 10 po et
    // payer l'entretien — on veut ici une bourse qui reste bien à 0.
    $quete->gabarit->update(['structure' => [...(array) $quete->gabarit->structure, 'butin' => ['or_base' => 0]]]);
    $quete->instancesMonstres()->update(['etat' => 'vaincu']);
    desFiges(array_fill(0, 20, 4));
    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);
    $resultat = acheverLaQuete($groupe);

    // Bourse à 0 : impossible de payer l'entretien, le mercenaire QUITTE le
    // groupe (ligne supprimée, à réengager plein tarif).
    expect($groupe->fresh()->mercenaires()->count())->toBe(0)
        ->and((int) $groupe->fresh()->or)->toBe(0);

    expect($resultat['mercenaires_entretien']['cout_total'])->toBe(0)
        ->and($resultat['mercenaires_entretien']['payes'])->toBe([])
        ->and(collect($resultat['mercenaires_entretien']['partis'])->pluck('nom')->all())->toBe(['Fauchard']);
});

it('donne aux alliés officiels leur Mind et leurs capacités de carte', function () {
    // Les cartes portent CINQ valeurs — Movement, Attack, Defend, Body ET Mind.
    // Notre table n'en gardait que quatre : un allié sans Mind est insensible
    // à la peur et au sommeil sans que personne l'ait décidé.
    $allies = Mercenaire::all()->keyBy('nom');

    // 8 (5 mercenaires humains + 3 compagnons animaux) + le Squelette
    // Hearthkin (First Light, lot C) + Gothar, le Prospecteur, la
    // Princesse Millandriel et Sir Ragnar (les QUATRE captifs de la mission
    // « secourir », chantier 3b 2026-10-04, « captifs-jetons » 2026-10-05,
    // Wizards of Morcar 2026-10-06) : même catalogue, aucun des cinq jamais
    // recrutable au hub.
    // + Sir Ragnar du livret de base (2026-11-20), Sigill et Udren (Spirit Queen, 2026-11-27) : captifs du classique seulement.
    // + Revelroot (lot E3, 2026-11-28) : captif du classique seulement, comme Sigill et Udren.
    // + Vander (lot E4, 2026-11-28, Crypt of Perpetual Darkness q. 2) : captif du classique seulement, stats de la carte de l'Elfe.
    expect($allies)->toHaveCount(18, 'les 5 mercenaires humains, les 3 compagnons animaux, le Squelette Hearthkin et les neuf captifs');
    expect((bool) $allies['Gothar']->captif)->toBeTrue()
        ->and((bool) $allies['Gothar']->octroi_seul)->toBeTrue();

    expect((int) $allies['Ogre mercenaire']->pv_mind)->toBe(1)
        ->and((int) $allies['Éclaireur']->pv_mind)->toBe(2);

    // Les trois animaux : plus endurants que les humains (5 PV contre 2), et
    // fragiles d'esprit en échange.
    expect((int) $allies['Loup']->pv_body)->toBe(5)
        ->and((int) $allies['Loup']->pv_mind)->toBe(1)
        ->and((bool) $allies['Loup']->animal)->toBeTrue();

    // « can attack diagonally » et « move before and after an attack ».
    expect($allies['Fauchard']->capacites)->toContain('attaque_diagonale')
        ->and($allies['Croc-sabre']->capacites)->toContain('attaque_diagonale')
        ->and($allies['Raptor apprivoisé']->capacites)->toContain('tacticien');

    // Et l'inverse : personne ne frappe en diagonale sans que sa carte le dise.
    expect($allies['Estafier']->capacites ?? [])->not->toContain('attaque_diagonale');
});

it('laisse un allié DIAGONAL frapper une cible que l\'orthogonal n\'atteint pas', function () {
    // La règle vit dans Grille::sontAdjacentes : sans le drapeau, une cible en
    // diagonale est à distance 2 en Manhattan, donc hors de portée.
    $grille = new App\Partie\Grille(['cases' => array_fill(0, 5, array_fill(0, 5, 's'))]);

    expect($grille->sontAdjacentes(2, 2, 3, 3))->toBeFalse()
        ->and($grille->sontAdjacentes(2, 2, 3, 3, true))->toBeTrue()
        // ⚠ Le drapeau élargit d'UNE case, pas plus : deux cases restent hors
        // de portée, en diagonale comme en ligne droite.
        ->and($grille->sontAdjacentes(2, 2, 4, 4, true))->toBeFalse()
        ->and($grille->sontAdjacentes(2, 2, 2, 4, true))->toBeFalse();
});

/** Quête démarrée avec UN allié recruté (Fauchard) et un seul monstre actif. */
function queteAvecAllie(): array
{
    $alice = connecterJoueur('alice');
    $groupe = creerGroupe('table-1', 20);
    $heros = creerHeros($alice, $groupe, 'Albrecht', 1);
    rendreGardien($groupe);
    $groupe->update(['or' => 500]);

    $merc = Mercenaire::where('nom', 'Fauchard')->firstOrFail();
    test()->postJson('/api/groupes/table-1/mercenaires', ['mercenaire_id' => $merc->id])->assertStatus(201);
    oublierQuetesFictivesDeGardien($groupe);
    test()->postJson('/api/groupes/table-1/quetes')->assertCreated();

    $quete = Quete::findOrFail($groupe->fresh()->quete_courante_id);
    $instance = $quete->instancesMonstres()->orderBy('id')->firstOrFail();
    $quete->instancesMonstres()->whereKeyNot($instance->id)->update(['etat' => 'vaincu']);
    $instance->update(['revele' => true]);

    return [$groupe, $quete, $heros, $groupe->fresh()->mercenaires()->first(), $instance->fresh()];
}

it('montre les alliés dans l\'initiative, entre les héros et les monstres — l\'ordre réel du round', function () {
    // René, 2026-10-01 : « ne devrait-on pas voir les alliés dans la barre
    // d'initiative ». Ils jouaient déjà après les héros et avant les monstres
    // (`jouerFinDeRound()`), mais l'initiative publiée les taisait.
    [, , , $allie, $instance] = queteAvecAllie();

    $initiative = collect($this->getJson('/api/groupes/table-1/etat')->assertOk()->json('initiative'));

    expect($initiative->pluck('entite')->all())->toBe(['heros', 'allie', 'monstre'])
        ->and($initiative[1]['id'])->toBe($allie->id)
        ->and($initiative[1]['nom'])->toBe('Fauchard')
        ->and($initiative[2]['id'])->toBe($instance->id);

    // Portrait de chaque unité (René, 2026-10-01 : « afficher le portrait des
    // unités avec leur nom en dessous ») — le même que sa figurine de carte.
    $entites = collect($this->getJson('/api/groupes/table-1/etat')->json('entites'));
    foreach ($initiative as $entree) {
        $type = $entree['entite'] === 'allie' ? 'allie' : $entree['entite'];
        $figurine = $entites->first(fn ($e) => $e['type'] === $type && $e['id'] === $entree['id']);

        expect($entree['image_url'])->toBeString()->not->toBe('')
            ->and($entree['image_url'])->toBe($figurine['image_url']);
    }
});

it('publie les DÉS et les PV d\'un allié qui attaque, pour sa scène de table', function () {
    [, $quete, , $allie, $instance] = queteAvecAllie();
    $contact = caseAdjacenteLibre($quete, (int) $allie->position_x, (int) $allie->position_y);
    $instance->update(['position_x' => $contact['x'], 'position_y' => $contact['y']]);

    desFiges(array_fill(0, 80, 4));

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);

    $attaque = $this->postJson('/api/groupes/table-1/choix', [
        'option_id' => 'attaquer_allie',
        'parametres' => ['cible_id' => $instance->id, 'cible_type' => 'monstre'],
    ])->assertStatus(202)->json('resultat');

    expect($attaque['type'])->toBe('attaque_allie')
        ->and($attaque['allie_id'])->toBe($allie->id)
        ->and($attaque['faces_attaque'])->not->toBeEmpty()
        ->and($attaque)->toHaveKeys(['faces_defense', 'face_touchante', 'face_defensive']);

    $scene = app(App\Partie\SceneDeTable::class)->depuisResultat($attaque, App\Models\Personnage::firstOrFail())[0];
    $acteur = collect($scene['acteurs'])->firstWhere('role', 'attaquant');

    expect($acteur['pv'])->toBe(['courant' => (int) $allie->fresh()->pv_body, 'max' => (int) $allie->mercenaire->pv_body])
        ->and($scene['jet']['atk'])->not->toBeEmpty();
});

it('déplace l\'allié VERS un monstre choisi, en TRAVERSANT un héros dans un couloir d\'une case', function () {
    // Remplace le test « il ne reste plus allie_immobile » de l'ancien
    // pilotage automatique — chantier 3a : c'est désormais le JOUEUR qui
    // choisit la destination (`se_deplacer_allie`), le moteur calcule le
    // chemin avec les mêmes règles qu'avant (franchit un compagnon, jamais
    // un monstre ni un meuble).
    [, $quete, $heros, $allie, $instance] = queteAvecAllie();

    // Un couloir d'une case, ligne y = 1 : allié (1,1), héros (2,1), monstre (6,1).
    $carte = $quete->carte;
    $grille = $carte->grille;
    $grille['cases'] = array_fill(0, 3, array_fill(0, 10, 'm'));
    for ($x = 1; $x <= 8; $x++) {
        $grille['cases'][1][$x] = 's';
    }
    foreach (['portes', 'mobilier', 'pieges', 'leviers', 'epreuves', 'terrain', 'glace', 'salles'] as $couche) {
        $grille[$couche] = [];
    }
    $carte->update(['grille' => $grille]);

    $allie->update(['position_x' => 1, 'position_y' => 1]);
    EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $heros->id)
        ->update(['position_x' => 2, 'position_y' => 1]);
    $instance->update(['position_x' => 6, 'position_y' => 1]);

    desFiges(array_fill(0, 80, 4));

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);

    // Le menu de l'allié ne propose qu'« Approcher » le monstre (pas de
    // cible attaquable sans bouger) : une seule destination.
    $menu = $this->getJson('/api/groupes/table-1/menu')->assertOk()->json();
    expect($menu['allie_id'])->toBe($allie->id);
    $destinations = collect($menu['menu']['options'])->firstWhere('id', 'se_deplacer_allie')['parametres']['destinations'];
    expect($destinations)->toHaveCount(1)
        ->and($destinations[0]['cle'])->toBe("vers:{$instance->id}");

    $deplacement = $this->postJson('/api/groupes/table-1/choix', [
        'option_id' => 'se_deplacer_allie',
        'parametres' => ['cle' => $destinations[0]['cle']],
    ])->assertStatus(202)->json('resultat');

    // Le Fauchard (Move 7) passe par la case du héros jusqu'au contact (5,1).
    expect($deplacement['type'])->toBe('deplacement_allie')
        ->and($deplacement['vers'])->toBe(['x' => 5, 'y' => 1]);

    $allie->refresh();
    expect([(int) $allie->position_x, (int) $allie->position_y])->toBe([5, 1]);

    // Désormais adjacent : le menu de l'allié propose l'attaque.
    $menu = $this->getJson('/api/groupes/table-1/menu')->assertOk()->json();
    expect(collect($menu['menu']['options'])->pluck('id')->all())->toContain('attaquer_allie');
});

// ---------------------------------------------------------------------------
// Les MONSTRES attaquent les alliés (René, 2026-10-04 : « Corrige le fait que
// les ennemis n'attaquent pas les alliés »). Jusque-là, un allié frappait sans
// jamais être frappé.
// ---------------------------------------------------------------------------

/** Pose le monstre au contact de l'allié, sur une case qui ne touche PAS le héros. */
function monstreContreAllieSeul(Quete $quete, EtatPersonnageQuete $etatHeros, $allie, $instance): void
{
    foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
        $x = (int) $allie->position_x + $dx;
        $y = (int) $allie->position_y + $dy;
        $loinDuHeros = abs($x - (int) $etatHeros->position_x) + abs($y - (int) $etatHeros->position_y) > 1;

        if ($loinDuHeros && caseQueteLibre($quete->fresh(), $x, $y)) {
            $instance->update(['position_x' => $x, 'position_y' => $y]);

            return;
        }
    }

    // Le héros est collé à l'allié de tous côtés : on l'éloigne.
    $etatHeros->update(['position_x' => null, 'position_y' => null]);
    $c = caseAdjacenteLibre($quete->fresh(), (int) $allie->position_x, (int) $allie->position_y);
    $instance->update(['position_x' => $c['x'], 'position_y' => $c['y']]);
}

it('un monstre au contact d\'un ALLIÉ seul l\'attaque, et l\'allié se défend aux boucliers BLANCS', function () {
    [, $quete, $heros, $allie, $instance] = queteAvecAllie();
    $etatHeros = EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $heros->id)->firstOrFail();
    // Un monstre de MÊLÉE : un archer tire sur la cible la plus FAIBLE, ce
    // qui est une autre règle (couverte ci-dessous).
    $instance->update(['pv_body' => 20, 'monstre_id' => App\Models\Monstre::where('nom_base', 'Orque')->value('id')]);
    $instance->refresh()->load('monstre'); // survit à l'allié, qui joue avant lui
    monstreContreAllieSeul($quete, $etatHeros, $allie, $instance);

    // Que des 5 : un bouclier BLANC — il pare pour un héros (et un allié), pas
    // pour un monstre. Le monstre ne marque aucun crâne, l'allié pare tout.
    desFiges(array_fill(0, 120, 5));

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);
    // L'allié attend (chantier 3a) : la phase des monstres ne s'ouvre que
    // quand lui aussi a joué son tour.
    $actions = collect(terminerTourAllie()->assertStatus(202)->json('resultat.tour_monstres.actions'));
    $attaque = $actions->firstWhere('type', 'attaque_monstre');

    expect($attaque)->not->toBeNull()
        ->and($attaque['cible']['type'])->toBe('allie')
        ->and($attaque['cible']['allie_id'])->toBe($allie->id)
        ->and($attaque['degats'])->toBe(0)
        ->and((int) $allie->fresh()->pv_body)->toBe((int) $allie->pv_body);
});

it('un allié à 0 PV est VAINCU, quitte la carte, et le journal l\'annonce', function () {
    [$groupe, $quete, $heros, $allie, $instance] = queteAvecAllie();
    $etatHeros = EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $heros->id)->firstOrFail();
    // Un monstre de MÊLÉE : un archer tire sur la cible la plus FAIBLE, ce
    // qui est une autre règle (couverte ci-dessous).
    $instance->update(['pv_body' => 20, 'monstre_id' => App\Models\Monstre::where('nom_base', 'Orque')->value('id')]);
    $instance->refresh()->load('monstre');
    $allie->update(['pv_body' => 1]);
    monstreContreAllieSeul($quete, $etatHeros, $allie, $instance);

    // Que des 1 : des crânes partout — l'allié ne pare rien.
    desFiges(array_fill(0, 120, 1));

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);
    $resultat = terminerTourAllie()->assertStatus(202)->json('resultat');
    $attaque = collect($resultat['tour_monstres']['actions'] ?? [])->firstWhere('type', 'attaque_monstre');

    expect($attaque['allie_vaincu'])->toBeTrue();

    $allie->refresh();
    expect($allie->etat)->toBe('vaincu')
        ->and($allie->position_x)->toBeNull();

    $lignes = app(App\Partie\JournalCombat::class)->depuisResultat($resultat, 'Albrecht');
    expect(collect($lignes)->pluck('texte')->implode(' | '))->toContain('quitte le combat');

    // Il n'apparaît plus dans l'état publié.
    expect(collect(app(App\Partie\EtatGroupe::class)->payload($groupe->fresh())['groupe']['mercenaires'] ?? [])
        ->pluck('id')->all())->not->toContain($allie->id);
});

it('héros ET allié au contact : le monstre garde le HÉROS pour cible (rien ne change sans allié plus proche)', function () {
    [, $quete, $heros, $allie, $instance] = queteAvecAllie();
    $etatHeros = EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $heros->id)->firstOrFail();
    // Un monstre de MÊLÉE : un archer tire sur la cible la plus FAIBLE, ce
    // qui est une autre règle (couverte ci-dessous).
    $instance->update(['pv_body' => 20, 'monstre_id' => App\Models\Monstre::where('nom_base', 'Orque')->value('id')]);
    $instance->refresh()->load('monstre');

    // Le monstre au contact du héros, l'allié collé au monstre de l'autre côté.
    $c = caseAdjacenteLibre($quete->fresh(), (int) $etatHeros->position_x, (int) $etatHeros->position_y);
    $instance->update(['position_x' => $c['x'], 'position_y' => $c['y']]);
    $a = caseAdjacenteLibre($quete->fresh(), $c['x'], $c['y']);
    $allie->update(['position_x' => $a['x'], 'position_y' => $a['y']]);

    desFiges(array_fill(0, 120, 5));

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);
    $attaque = collect(terminerTourAllie()->assertStatus(202)->json('resultat.tour_monstres.actions'))
        ->firstWhere('type', 'attaque_monstre');

    expect($attaque['cible']['personnage_id'] ?? null)->toBe($heros->id);
});

it('la scène de table d\'un allié frappé montre l\'allié en défenseur, avec ses PV', function () {
    [, $quete, $heros, $allie, $instance] = queteAvecAllie();
    $etatHeros = EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $heros->id)->firstOrFail();
    // Un monstre de MÊLÉE : un archer tire sur la cible la plus FAIBLE, ce
    // qui est une autre règle (couverte ci-dessous).
    $instance->update(['pv_body' => 20, 'monstre_id' => App\Models\Monstre::where('nom_base', 'Orque')->value('id')]);
    $instance->refresh()->load('monstre');
    monstreContreAllieSeul($quete, $etatHeros, $allie, $instance);
    desFiges(array_fill(0, 120, 5));

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);
    $attaque = collect(terminerTourAllie()->assertStatus(202)->json('resultat.tour_monstres.actions'))
        ->firstWhere('type', 'attaque_monstre');

    $scene = app(App\Partie\SceneDeTable::class)->depuisResultat($attaque, App\Models\Personnage::firstOrFail())[0];
    $defenseur = collect($scene['acteurs'])->firstWhere('role', 'defenseur');

    expect($scene['genre'])->toBe('attaque')
        ->and($defenseur)->not->toBeNull()
        ->and($defenseur['pv']['courant'])->toBe((int) $allie->fresh()->pv_body);
});

it('un ARCHER vise l\'allié s\'il est la cible la plus faible en vue — même règle que pour les héros', function () {
    [, $quete, $heros, $allie, $instance] = queteAvecAllie();
    $etatHeros = EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $heros->id)->firstOrFail();
    $instance->update(['pv_body' => 20, 'monstre_id' => App\Models\Monstre::where('nom_base', 'Archer squelette')->value('id')]);
    $instance->refresh()->load('monstre');
    $allie->update(['pv_body' => 1]); // plus faible que le héros (8 PV)
    monstreContreAllieSeul($quete, $etatHeros, $allie, $instance);
    desFiges(array_fill(0, 120, 5));

    $this->postJson('/api/groupes/table-1/choix', ['option_id' => 'attendre'])->assertStatus(202);
    $attaque = collect(terminerTourAllie()->assertStatus(202)->json('resultat.tour_monstres.actions'))
        ->firstWhere('type', 'attaque_monstre');

    expect($attaque['cible']['type'] ?? null)->toBe('allie');
});
