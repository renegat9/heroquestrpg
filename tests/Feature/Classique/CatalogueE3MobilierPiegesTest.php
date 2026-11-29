<?php

declare(strict_types=1);

use App\Engine\Des\LanceurDes;
use App\Engine\Des\LanceurDeterministe;
use App\Engine\MotsClesQuete;
use App\Jobs\GenererMenu;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\InstanceMonstre;
use App\Models\Mobilier;
use App\Models\Personnage;
use App\Models\Piege;
use App\Models\Quete;
use App\Partie\AssembleurCarte;
use App\Partie\BestiaireGroupe;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CatalogueConstructeur;
use App\Partie\Classique\CoffresPieges;
use App\Partie\Classique\NotesDeQuete;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\DemarreurQuete;
use App\Partie\MoteurPieges;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\SortDreadSeeder;
use Database\Seeders\SortSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LE CATALOGUE DU LOT E3 — meubles et pièges des livrets (2026-11-28). Plateau inventé (`DocumentExemple`) ; les règles
 * citées viennent des livrets (hors dépôt).
 *   - Piège de GAZ sur un coffre : AJOUTÉ (`coffres_pieges`, toute la salle à 1 PV, ou un seul héros à 2 PV).
 *   - Piège de coffre à dégât fixe, flèche de statue comprise : AUCUNE ligne, `coffres_pieges[].degats` suffit.
 *   - Stalactite : déjà au catalogue ; une figure qui marche dessus ne la déclenche pas (aucune clé : c'est structurel).
 *   - Piège d'errants invisible : une NOTE de case (entrée, jouée une fois : arrêt + errants), pas une ligne `pieges`.
 *   - Bureau, Chaise, Lutrin, Piège de sommeil, Chausse-trappes cachées, Piège de porte : NON ajoutés (mécanique neuve, ou
 *     emprise non tranchée). Leur absence est épinglée à la fin, pour qu'aucune ligne décorative n'apparaisse.
 */
beforeEach(function () {
    $this->seed([ClasseHerosSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class,
        ObjetSeeder::class, SortSeeder::class, SortDreadSeeder::class]);
});

/** La campagne d'essai, une quête : aucun monstre, piège, terrain ni meuble de l'exemple, fin « sortir ». */
function campagneE3(array $quete = []): array
{
    $campagne = DocumentExemple::campagne();
    $campagne['prerequis_heros'] = [];
    $campagne['quetes'][0] = array_replace($campagne['quetes'][0], [
        'monstres' => [], 'pieges' => [], 'terrain' => [], 'mobilier' => [], 'blocs' => [],
        'fin' => ['type' => 'sortir', 'libelle' => 'Ressortir.'],
    ], $quete);

    return $campagne;
}

function codesE3(array $campagne): array
{
    return array_column(app(ValidationCampagne::class)->valider($campagne), 'code');
}

function herosE3(string $pseudo, string $nom): Personnage
{
    $compte = connecterJoueur($pseudo);

    return Personnage::create([
        'joueur_id' => $compte->id, 'nom' => $nom, 'classe' => $nom === 'Albrecht' ? 'barbare' : 'nain', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 30, 'pv_body' => 30, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
}

/**
 * Albrecht, groupe créé, quête 1 ouverte. Avec `$deuxieme`, Brunhild rejoint le groupe, dans la même salle de départ ;
 * `heros` est celui qui a la main.
 *
 * @return array{code: string, groupe: Groupe, quete: Quete, heros: Personnage, autre: ?Personnage}
 */
function partieE3(object $test, array $campagne, bool $deuxieme = false): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $albrecht = herosE3('alice', 'Albrecht');
    $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $albrecht->id])
        ->assertCreated()->json('groupe.identifiant');
    $autre = null;
    if ($deuxieme) {
        $autre = herosE3('bob', 'Brunhild');
        $test->postJson("/api/groupes/{$code}/joueurs", ['personnage_id' => $autre->id])->assertSuccessful();
        $test->actingAs(\App\Auth\JoueurAuthentifiable::find($albrecht->joueur_id), 'joueur');
    }
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();

    return [
        'code' => $code, 'groupe' => $groupe, 'autre' => $autre, 'heros' => $albrecht,
        'quete' => Quete::findOrFail($groupe->refresh()->quete_courante_id),
    ];
}

function choixE3(object $test, array $partie, string $option, array $parametres = []): \Illuminate\Testing\TestResponse
{
    Cache::forget(GenererMenu::cleDuHeros($partie['groupe'], $partie['heros']));
    $test->getJson("/api/groupes/{$partie['code']}/menu")->assertOk();

    return $test->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => $option, 'parametres' => $parametres]);
}

/** Le héros se déplace par la vraie route jusqu'à (x, y), dés de déplacement imposés (6). */
function deplacerE3(object $test, array $partie, int $x, int $y): \Illuminate\Testing\TestResponse
{
    app()->instance(LanceurDes::class, new LanceurDeterministe(array_fill(0, 40, 6)));

    return choixE3($test, $partie, 'se_deplacer', ['x' => $x, 'y' => $y]);
}

/** Une quête dont la salle de départ (`entree`) porte un coffre piégé, et une note qui donne 50 pièces d'or à la fouille. */
function coffreE3(array $coffre): array
{
    return campagneE3([
        'coffres_pieges' => [$coffre],
        'notes' => [['repere' => 'A', 'quand' => ['declencheur' => 'fouille_tresor', 'cible' => ['salle' => 'entree']], 'alors' => [['effet' => 'or', 'or' => 50]]]],
    ]);
}

/** Le vivier des pièges de sol d'un donjon GÉNÉRÉ, avec toutes les boîtes allumées (le pire cas pour une réserve). */
function viverE3(): \Illuminate\Support\Collection
{
    return (new ReflectionMethod(AssembleurCarte::class, 'piegesDeSol'))
        ->invoke(app(AssembleurCarte::class), BestiaireGroupe::manuel(DemarreurQuete::BOITES_THEMATIQUES));
}

// ---------------------------------------------------------------- 1. Le piège de gaz : catalogue et validation

it('« Piège de gaz » est publié au constructeur : slug, piège de coffre, et seuls les pièges de coffre sont marqués ainsi', function () {
    $couches = app(CatalogueConstructeur::class)->payload()['couches'];
    $ligne = collect($couches['pieges'])->firstWhere('slug', 'piege-de-gaz');

    expect($ligne)->toMatchArray(['nom' => 'Piège de gaz', 'coffre' => true])
        ->and(collect($couches['pieges'])->where('coffre', true)->pluck('slug')->sort()->values()->all())
        ->toBe(Piege::all()
            ->filter(fn (Piege $p) => data_get($p->effet, 'declencheur') === 'ouverture_tresor')
            ->map(fn (Piege $p) => CatalogueConstructeur::slug($p->nom))
            ->sort()->values()->all());
});

it('valide un coffre au piège de gaz : toute la salle à ses dégâts, ou un seul héros ; refuse « toute la salle » sans dégâts', function () {
    expect(codesE3(coffreE3(['salle' => 'entree', 'piege' => 'piege-de-gaz', 'degats' => 1, 'toute_la_salle' => true])))->toBe([])
        ->and(codesE3(coffreE3(['salle' => 'entree', 'piege' => 'piege-de-gaz', 'degats' => 2])))->toBe([])
        ->and(codesE3(coffreE3(['salle' => 'entree', 'piege' => 'piege-de-gaz'])))->toBe([])
        ->and(codesE3(coffreE3(['salle' => 'entree', 'piege' => 'piege-de-gaz', 'toute_la_salle' => true])))->toBe([ValidationCampagne::VALEUR_INVALIDE]);
});

it('fouiller le trésor déclenche le piège de gaz : chaque héros de la salle perd 1 PV, puis la note donne l\'or', function () {
    $partie = partieE3($this, coffreE3(['salle' => 'entree', 'piege' => 'piege-de-gaz', 'degats' => 1, 'toute_la_salle' => true]), true);

    choixE3($this, $partie, 'fouiller_tresor')->assertStatus(202)->assertJsonPath('resultat.issue', 'note');

    expect([(int) $partie['heros']->fresh()->pv_body, (int) $partie['autre']->fresh()->pv_body])->toBe([29, 29])
        ->and((int) $partie['heros']->fresh()->or)->toBe(50)
        ->and(app(CoffresPieges::class)->actif($partie['quete']->fresh(), 0))->toBeNull();
});

it('le piège de gaz à UN seul héros (2 PV) n\'atteint que le fouilleur', function () {
    $partie = partieE3($this, coffreE3(['salle' => 'entree', 'piege' => 'piege-de-gaz', 'degats' => 2]), true);

    choixE3($this, $partie, 'fouiller_tresor')->assertStatus(202);

    expect([(int) $partie['heros']->fresh()->pv_body, (int) $partie['autre']->fresh()->pv_body])->toBe([28, 30]);
});

// ---------------------------------------------------------------- 2. Hors du RPG

it('hors du RPG : le piège de gaz est réservé au classique, et le vivier des pièges de sol d\'un donjon généré ne le contient jamais', function () {
    expect(MoteurPieges::RESERVES_AU_CLASSIQUE)->toContain('Piège de gaz')
        ->and(viverE3()->pluck('nom')->all())->not->toContain('Piège de gaz')
        ->and(Piege::where('nom', 'Piège de gaz')->firstOrFail()->effet)->toHaveKey('declencheur', 'ouverture_tresor');
});

// ---------------------------------------------------------------- 3. Pas de ligne : le dégât fixe suffit

it('un piège de coffre à dégât fixe n\'a besoin d\'aucune ligne : `degats` seul suffit (ici 3 PV, comme la flèche de statue)', function () {
    $partie = partieE3($this, coffreE3(['salle' => 'entree', 'degats' => 3]));
    $coffre = app(CoffresPieges::class)->actif($partie['quete'], 0);

    expect(codesE3(coffreE3(['salle' => 'entree', 'degats' => 3])))->toBe([])
        ->and($coffre)->not->toBeNull()
        ->and(app(CoffresPieges::class)->nom($coffre))->toBe('Piège de coffre');

    choixE3($this, $partie, 'fouiller_tresor')->assertStatus(202);

    expect((int) $partie['heros']->fresh()->pv_body)->toBe(27);
});

// ---------------------------------------------------------------- 4. La Stalactite : déjà au catalogue, les figures ne la déclenchent pas

it('la Stalactite : réservée au classique, 1 PV de Body ; une figure qui marche sur sa case ne la déclenche pas', function () {
    $ligne = Piege::where('nom', 'Stalactite')->firstOrFail();
    expect($ligne->boite)->toBe('horreur_des_glaces')
        ->and(data_get($ligne->effet, 'degats_pv_body'))->toBe(1)
        ->and(MoteurPieges::RESERVES_AU_CLASSIQUE)->toContain('Stalactite');

    // Le gobelin marche de (10, 2) vers le héros en (7, 2) : sa route passe par la Stalactite en (9, 2), et s'arrête en (8, 2),
    // où une note d'entrée attend. Si une figure déclenchait la Stalactite ou une note d'entrée, on le verrait ci-dessous.
    $campagne = campagneE3([
        'monstres' => [['slug' => 'gobelin', 'x' => 10, 'y' => 2]],
        'pieges' => [['slug' => 'stalactite', 'x' => 9, 'y' => 2]],
        'notes' => [['repere' => 'E', 'quand' => ['declencheur' => 'entree', 'cible' => ['case' => ['x' => 8, 'y' => 2]]],
            'alors' => [['effet' => 'texte', 'texte' => 'Un bruit de pas.']]]],
    ]);
    expect(codesE3($campagne))->toBe([]);
    $partie = partieE3($this, $campagne);
    $partie['quete']->etatsPersonnages()->update(['position_x' => 7, 'position_y' => 2]);
    InstanceMonstre::where('quete_id', $partie['quete']->id)->firstOrFail()->update(['revele' => true]);

    choixE3($this, $partie, 'attendre')->assertStatus(202);

    $quete = $partie['quete']->fresh();
    $gobelin = $quete->instancesMonstres()->firstOrFail();
    $piege = collect($quete->carte->grille['pieges'])->firstWhere('x', 9);
    $declenchements = Evenement::where('groupe_id', $partie['groupe']->id)->get()
        ->filter(fn ($e) => str_contains((string) json_encode($e->payload), 'piege_declenche'));

    expect([(int) $gobelin->position_x, (int) $gobelin->position_y])->toBe([8, 2], 'le gobelin doit avoir traversé la case')
        ->and($piege['etat'])->toBe(MoteurPieges::ETAT_CACHE)
        ->and($quete->notes_jouees ?? [])->toBeEmpty('une figure n\'entre pas dans une salle, elle ne signale rien')
        ->and($declenchements)->toBeEmpty();
});

// ---------------------------------------------------------------- 5. Le piège d'errants invisible : une note, jouée une fois

it('le piège d\'errants invisible : une note de case, jouée UNE fois ; une seconde entrée ne fait plus surgir personne', function () {
    $campagne = campagneE3([
        'monstre_errant' => ['slug' => 'squelette', 'nombre' => 2],
        'notes' => [['repere' => 'W', 'quand' => ['declencheur' => 'entree', 'cible' => ['case' => ['x' => 9, 'y' => 3]]],
            'alors' => [['effet' => 'arreter'], ['effet' => 'errants']]]],
    ]);
    expect(codesE3($campagne))->toBe([]);
    $partie = partieE3($this, $campagne);
    $partie['quete']->etatsPersonnages()->update(['position_x' => 8, 'position_y' => 3]);

    deplacerE3($this, $partie, 9, 3)->assertAccepted();

    $quete = $partie['quete']->fresh();
    expect([(int) $quete->etatsPersonnages()->first()->position_x, (int) $quete->etatsPersonnages()->first()->position_y])->toBe([9, 3])
        ->and($quete->instancesMonstres()->count())->toBe(2)
        ->and($quete->notes_jouees)->toBe([0]);

    // Le héros repasse par la case : la note est déjà jouée, et rien ne surgit.
    app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::ENTREE, ['case' => ['x' => 9, 'y' => 3], 'salle' => 'galerie'], $partie['heros']);

    expect($quete->fresh()->instancesMonstres()->count())->toBe(2);
});

// ---------------------------------------------------------------- 6. Les éléments écartés : épinglés

it('les éléments écartés du lot E3 n\'ont AUCUNE ligne au catalogue : leur mécanique n\'existe pas encore', function () {
    // Piège de sommeil : un piège ne lance que des sorts de DÉGÂTS (`MoteurDread::lancerSortDePiege()`), jamais le Sommeil.
    // Chausse-trappes cachées : la sortie est « arrêt sans dégât sur un jet non blanc, sans fin de tour » — ni `des_combat`
    // ni `esquive_sur_bouclier` ne disent cela. Piège de porte : une porte piégée qui en ouvre deux, et des morts-vivants qui
    // jouent avant les héros — aucun piège de porte n'existe. Bureau, Chaise : glissement d'un meuble, aucun lecteur.
    // Lutrin : emprise non tranchée (dessin mesuré ≈ 1,6 × 2,5 cases : 2×2 ou 2×3), et son texte n'a pas de déclencheur.
    expect(Piege::whereIn('nom', ['Piège de sommeil', 'Chausse-trappes cachées', 'Piège de porte'])->count())->toBe(0)
        ->and(Mobilier::whereIn('nom', ['Bureau', 'Chaise', 'Lutrin'])->count())->toBe(0);
});

it('un piège de coffre ne se pose pas au sol : la validation le refuse en le nommant', function () {
    $refus = app(ValidationCampagne::class)->valider(campagneE3(['pieges' => [['slug' => 'piege-de-gaz', 'x' => 4, 'y' => 4]]]));

    expect(collect($refus)->pluck('chemin')->filter(fn ($c) => str_contains((string) $c, 'pieges'))->values()->all())->not->toBe([])
        ->and(collect($refus)->pluck('message')->implode(' '))->toContain('piège de coffre');
});
