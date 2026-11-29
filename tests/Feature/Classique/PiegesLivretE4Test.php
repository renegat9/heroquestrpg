<?php

declare(strict_types=1);

use App\Engine\Des\LanceurDes;
use App\Engine\Des\LanceurDeterministe;
use App\Engine\MotsClesQuete;
use App\Jobs\GenererMenu;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\InstanceMonstre;
use App\Models\Monstre;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\AssembleurCarte;
use App\Partie\BestiaireGroupe;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CatalogueConstructeur;
use App\Partie\Classique\CoffresPieges;
use App\Partie\Classique\NotesDeQuete;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\DemarreurQuete;
use App\Partie\FabriqueGrille;
use App\Partie\MoteurDread;
use App\Partie\MoteurPieges;
use App\Partie\ResolveurTour;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\ConditionSeeder;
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
 * LE LOT E4 — TROIS PIÈGES DE LIVRET (mode classique, 2026-11-28). Sources, hors dépôt (`~/heroquest-livrets`) :
 *   - Piège de SOMMEIL d'un coffre : *Spirit Queen's Torment* p. 7, quête 4, note D (« a Sleep spell is cast on up to two of
 *     the heroes in this room. Both secret doors then open. »).
 *   - Piège de PORTE : *Spirit Queen's Torment* p. 8, quête 5, note B (« Both doors are trapped. If either door is opened
 *     without disarming the trap, both doors open and the undead take a turn before the heroes! »).
 *   - Chausse-trappes CACHÉES : *Rise of the Dread Moon* p. 3 (« Caltrops ») et p. 4 (l'Éthéré est insensible aux pièges).
 * Plateau et héros INVENTÉS (`DocumentExemple`) : aucune quête de livret dans le dépôt. Les jets sont déterministes : un d6 par
 * dé lancé ; un dé de combat vaut 1-3 crâne, 4-5 bouclier blanc, 6 bouclier noir. Deux d6 de mouvement (6, 6) avant le reste.
 */

beforeEach(function () {
    $this->seed([ClasseHerosSeeder::class, ConditionSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class,
        TerrainSeeder::class, ObjetSeeder::class, SortSeeder::class, SortDreadSeeder::class]);
});

/** La campagne d'essai, une quête : aucun monstre, piège, terrain ni meuble de l'exemple, sauf ce que le test pose. */
function e4Campagne(array $quete = []): array
{
    $campagne = DocumentExemple::campagne();
    $campagne['prerequis_heros'] = [];
    $campagne['quetes'][0] = array_replace($campagne['quetes'][0], [
        'monstres' => [], 'pieges' => [], 'terrain' => [], 'mobilier' => [], 'blocs' => [], 'notes' => [],
        'fin' => ['type' => 'sortir', 'libelle' => 'Ressortir.'],
    ], $quete);

    return $campagne;
}

function e4Codes(array $campagne): array
{
    return array_column(app(ValidationCampagne::class)->valider($campagne), 'code');
}

function e4Heros(string $pseudo, string $nom, int $mind = 2): Personnage
{
    $compte = connecterJoueur($pseudo);

    return Personnage::create([
        'joueur_id' => $compte->id, 'nom' => $nom, 'classe' => $nom === 'Albrecht' ? 'barbare' : 'nain', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => $mind, 'pv_body_max' => 30, 'pv_body' => 30, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
}

/**
 * Albrecht fonde le groupe et ouvre la quête 1. `$autres` : des héros qui rejoignent le groupe, dans la salle de départ.
 *
 * @param  list<Personnage>  $autres
 * @return array{code: string, groupe: Groupe, quete: Quete, heros: Personnage, autres: list<Personnage>}
 */
function e4Partie(object $test, array $campagne, array $autres = []): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $albrecht = e4Heros('alice', 'Albrecht');
    $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $albrecht->id])
        ->assertCreated()->json('groupe.identifiant');

    // Chaque héros rejoint le groupe SOUS LE COMPTE QUI LE POSSÈDE (`connecterJoueur()` a changé le compte courant).
    foreach ($autres as $autre) {
        $test->actingAs(\App\Auth\JoueurAuthentifiable::find($autre->joueur_id), 'joueur');
        $test->postJson("/api/groupes/{$code}/joueurs", ['personnage_id' => $autre->id])->assertSuccessful();
    }
    $test->actingAs(\App\Auth\JoueurAuthentifiable::find($albrecht->joueur_id), 'joueur');

    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();

    return [
        'code' => $code, 'groupe' => $groupe, 'heros' => $albrecht, 'autres' => $autres,
        'quete' => Quete::findOrFail($groupe->refresh()->quete_courante_id),
    ];
}

/** Une option du menu, choisie par la vraie route ; `$des` : la suite des d6 (à défaut, des 1 : aucune rupture, aucun bouclier). */
function e4Choix(object $test, array $partie, string $option, array $parametres = [], array $des = []): \Illuminate\Testing\TestResponse
{
    app()->instance(LanceurDes::class, new LanceurDeterministe($des === [] ? array_fill(0, 200, 1) : $des));
    Cache::forget(GenererMenu::cleDuHeros($partie['groupe'], $partie['heros']));
    $test->getJson("/api/groupes/{$partie['code']}/menu")->assertOk();

    return $test->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => $option, 'parametres' => $parametres]);
}

/**
 * Le héros se déplace par la vraie route jusqu'à (x, y), avec la suite de d6 donnée (la même valeur partout : le menu et la
 * résolution lancent les mêmes dés, dans un ordre qu'on ne pilote pas ; une suite uniforme rend le trajet exact).
 */
function e4Deplacer(object $test, array $partie, int $x, int $y, int $valeur = 6): \Illuminate\Testing\TestResponse
{
    return e4Choix($test, $partie, 'se_deplacer', ['x' => $x, 'y' => $y], array_fill(0, 80, $valeur));
}

/**
 * Le plateau de la quête 1 : deux salles (entrée, galerie), deux portes — A entre elles, B vers le couloir du nord —, un
 * gobelin dans la galerie, un piège de porte sur CHAQUE porte, côté entrée. Chaque piège déclenche sa note : l'autre porte
 * s'ouvre, et le gobelin (rang 0) joue son tour.
 */
function e4Porte(array $extra = []): array
{
    return e4Campagne(array_replace([
        'portes' => [
            ['x' => 6, 'y' => 3, 'cote' => 'e', 'type' => 'normale'],
            ['x' => 3, 'y' => 2, 'cote' => 'n', 'type' => 'normale'],
        ],
        'monstres' => [['slug' => 'gobelin', 'x' => 8, 'y' => 3]],
        'pieges' => [
            ['slug' => 'piege-de-porte', 'x' => 6, 'y' => 3],
            ['slug' => 'piege-de-porte', 'x' => 3, 'y' => 2],
        ],
        'notes' => [
            ['repere' => 'A', 'quand' => ['declencheur' => 'piege_declenche', 'cible' => ['case' => ['x' => 6, 'y' => 3]]],
                'alors' => [['effet' => 'ouvrir_porte', 'porte' => 1], ['effet' => 'jouer_tour', 'monstres' => [0]]]],
            ['repere' => 'B', 'quand' => ['declencheur' => 'piege_declenche', 'cible' => ['case' => ['x' => 3, 'y' => 2]]],
                'alors' => [['effet' => 'ouvrir_porte', 'porte' => 0], ['effet' => 'jouer_tour', 'monstres' => [0]]]],
        ],
    ], $extra));
}

/** L'état d'une porte de la grille, lue par son arête normalisée (x, y, côté e|s). */
function e4EtatPorte(Quete $quete, int $x, int $y, string $cote): ?string
{
    foreach ((array) ($quete->fresh()->carte->grille['portes'] ?? []) as $porte) {
        if ((int) $porte['x'] === $x && (int) $porte['y'] === $y && $porte['cote'] === $cote) {
            return $porte['etat'] ?? null;
        }
    }

    return null;
}

function e4EtatPiege(Quete $quete, int $x, int $y): ?string
{
    foreach ((array) ($quete->fresh()->carte->grille['pieges'] ?? []) as $entree) {
        if ((int) $entree['x'] === $x && (int) $entree['y'] === $y) {
            return $entree['etat'] ?? null;
        }
    }

    return null;
}

/** La position d'un héros, par sa ligne d'état. */
function e4Case(Quete $quete, Personnage $heros): array
{
    $etat = $quete->fresh()->etatsPersonnages()->where('personnage_id', $heros->id)->firstOrFail();

    return [(int) $etat->position_x, (int) $etat->position_y];
}

// ---------------------------------------------------------------- 1. Catalogue, registres, isolement

it('les trois pièges sont publiés au constructeur : le Sommeil en coffre, le piège de porte sur une porte, les chausse-trappes sans marque', function () {
    $couches = app(CatalogueConstructeur::class)->payload()['couches'];
    $ligne = fn (string $slug) => collect($couches['pieges'])->firstWhere('slug', $slug);

    expect($ligne('piege-de-sommeil'))->toMatchArray(['nom' => 'Piège de Sommeil', 'coffre' => true, 'porte' => false])
        ->and($ligne('piege-de-porte'))->toMatchArray(['nom' => 'Piège de porte', 'coffre' => false, 'porte' => true])
        ->and($ligne('chausse-trappes-cachees'))->toMatchArray(['nom' => 'Chausse-trappes cachées', 'coffre' => false, 'porte' => false]);
});

it('les trois pièges sont réservés au classique : le vivier des pièges de sol d\'un donjon GÉNÉRÉ ne les contient jamais', function () {
    $vivier = (new ReflectionMethod(AssembleurCarte::class, 'piegesDeSol'))
        ->invoke(app(AssembleurCarte::class), BestiaireGroupe::manuel(DemarreurQuete::BOITES_THEMATIQUES))->pluck('nom')->all();

    expect(MoteurPieges::RESERVES_AU_CLASSIQUE)->toContain('Piège de Sommeil', 'Piège de porte', 'Chausse-trappes cachées')
        ->and($vivier)->not->toContain('Piège de Sommeil', 'Piège de porte', 'Chausse-trappes cachées');
});

it('une quête qui n\'a pas de document construit ne reçoit AUCUNE note : le signal du piège n\'y fait rien', function () {
    $quete = new Quete();

    expect($quete->estConstruite())->toBeFalse()
        ->and(app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::PIEGE_DECLENCHE, ['case' => ['x' => 1, 'y' => 1], 'salle' => null]))
        ->toBe([]);
});

// ---------------------------------------------------------------- 2. Validation (refus nommés)

it('un piège de porte se pose sur l\'une des DEUX cases d\'une porte, des deux côtés', function () {
    expect(e4Codes(e4Porte()))->toBe([])
        ->and(e4Codes(e4Porte(['pieges' => [['slug' => 'piege-de-porte', 'x' => 7, 'y' => 3]]])))->toBe([]);
});

it('un piège de porte posé hors d\'une porte est refusé, en le nommant', function () {
    $refus = app(ValidationCampagne::class)->valider(e4Porte(['pieges' => [['slug' => 'piege-de-porte', 'x' => 4, 'y' => 4]]]));

    expect(collect($refus)->pluck('message')->implode(' '))->toContain('piège de porte')
        ->and(collect($refus)->pluck('chemin')->filter(fn ($c) => str_contains((string) $c, 'pieges'))->values()->all())->not->toBe([]);
});

it('un Sommeil de coffre refuse les dégâts fixes et la salle entière : il touche les héros qu\'il désigne', function () {
    $coffre = fn (array $en) => e4Campagne(['coffres_pieges' => [['salle' => 'entree', 'piege' => 'piege-de-sommeil'] + $en]]);

    expect(e4Codes($coffre([])))->toBe([])
        ->and(e4Codes($coffre(['degats' => 1])))->toBe([ValidationCampagne::VALEUR_INVALIDE])
        // Les deux refus (dégâts fixes, puis salle entière) sont tous deux nommés : la liste ne doit contenir que ce code.
        ->and(array_values(array_unique(e4Codes($coffre(['toute_la_salle' => true, 'degats' => 1])))))->toBe([ValidationCampagne::VALEUR_INVALIDE]);
});

it('la note « jouer leur tour » exige au moins une figure posée, et un rang qui existe', function () {
    $note = fn (array $monstres) => e4Campagne([
        'monstres' => [['slug' => 'gobelin', 'x' => 8, 'y' => 3]],
        'notes' => [['repere' => 'A', 'quand' => ['declencheur' => 'fouille_tresor', 'cible' => ['salle' => 'entree']],
            'alors' => [['effet' => 'jouer_tour', 'monstres' => $monstres]]]],
    ]);

    expect(e4Codes($note([0])))->toBe([])
        ->and(e4Codes($note([])))->not->toBe([])
        ->and(e4Codes($note([5])))->not->toBe([]);
});

// ---------------------------------------------------------------- 3. Le Sommeil d'un coffre, joué

/** La partie du Sommeil : un coffre 1×1 en (4, 3) au milieu de l'entrée, une porte secrète que la note ouvre ; les héros posés. */
function e4PartieSommeil(object $test, array $positions): array
{
    $partie = e4Partie($test, e4Campagne([
        'mobilier' => [['slug' => 'coffre', 'x' => 4, 'y' => 3, 'rotation' => 0]],
        'portes' => [['x' => 3, 'y' => 2, 'cote' => 'n', 'type' => 'secrete']],
        'coffres_pieges' => [['salle' => 'entree', 'piege' => 'piege-de-sommeil']],
        'notes' => [['repere' => 'A', 'quand' => ['declencheur' => 'piege_declenche', 'cible' => ['salle' => 'entree']],
            'alors' => [['effet' => 'reveler_porte', 'porte' => 0], ['effet' => 'ouvrir_porte', 'porte' => 0]]]],
    ]), [e4Heros('bob', 'Brunhild', 1), e4Heros('carl', 'Cedric', 3)]);
    foreach ([$partie['heros'], ...$partie['autres']] as $i => $heros) {
        $partie['quete']->etatsPersonnages()->where('personnage_id', $heros->id)->update(['position_x' => $positions[$i][0], 'position_y' => $positions[$i][1]]);
    }

    return $partie;
}

it('René, 2026-11-29 : le Sommeil endort les DEUX héros les plus PROCHES du coffre ; le plus loin reste éveillé ; la note ouvre la porte', function () {
    // Albrecht (le fouilleur) et Cedric au contact du coffre ; Brunhild, la plus faible en Esprit, loin : c'est la distance qui compte.
    $partie = e4PartieSommeil($this, [[4, 4], [2, 5], [5, 3]]);

    e4Choix($this, $partie, 'fouiller_tresor')->assertSuccessful();

    $dort = fn (Personnage $p) => app(MoteurDread::class)->herosSousCondition($p->fresh(), 'Endormi');
    expect($dort($partie['heros']))->toBeTrue()
        ->and($dort($partie['autres'][1]))->toBeTrue()
        ->and($dort($partie['autres'][0]))->toBeFalse()
        ->and(e4EtatPorte($partie['quete'], 3, 1, 's'))->toBe('ouverte')
        ->and($partie['quete']->fresh()->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->value('a_joue'))->toBeTrue();
});

it('partie d\'essai E4 : l\'endormi du coffre tente son réveil au début de CHAQUE tour (Esprit, un 6) — il ne dort pas pour toujours', function () {
    $partie = e4PartieSommeil($this, [[4, 4], [2, 5], [5, 3]]);
    e4Choix($this, $partie, 'fouiller_tresor')->assertSuccessful();

    $endormi = $partie['heros']->fresh();
    $source = $endormi->conditions()->where('nom', 'Endormi')->first()?->pivot->source;
    expect($source)->toBe('sort_dread:Sommeil')
        ->and(app(\App\Partie\MoteurSorts::class)->conditionsARompre($endormi))->toContain('Endormi');

    // Un 6 au jet de rupture : réveillé.
    app()->instance(LanceurDes::class, new LanceurDeterministe(array_fill(0, 20, 6)));
    $jet = app(\App\Partie\MoteurSorts::class)->tenterRuptureHeros($endormi, 'Endormi');
    expect($jet['rompu'])->toBeTrue()
        ->and(app(MoteurDread::class)->herosSousCondition($endormi->fresh(), 'Endormi'))->toBeFalse();
});

it('René, 2026-11-29 : à égalité de distance, le hasard tranche — les dés du lanceur désignent qui reste éveillé', function (array $des, int $eveille) {
    // Les trois héros au contact du coffre (distance 1) : trois dés par héros, dans l'ordre des héros, font l'ordre de tirage.
    $partie = e4PartieSommeil($this, [[4, 4], [3, 3], [5, 3]]);
    e4Choix($this, $partie, 'fouiller_tresor', [], [...$des, ...array_fill(0, 100, 1)])->assertSuccessful();

    $heros = [$partie['heros'], ...$partie['autres']];
    foreach ($heros as $i => $h) {
        expect(app(MoteurDread::class)->herosSousCondition($h->fresh(), 'Endormi'))->toBe($i !== $eveille, "héros $i");
    }
})->with([
    'Brunhild tire le plus haut' => [[1, 1, 1, 6, 6, 6, 1, 1, 1], 1],
    'Albrecht tire le plus haut' => [[6, 6, 6, 1, 1, 1, 2, 2, 2], 0],
    'Cedric tire le plus haut' => [[2, 2, 2, 1, 1, 1, 5, 5, 5], 2],
]);

it('un coffre dont le piège est DÉSAMORCÉ ne réveille personne : le Sommeil part à la fouille, pas avant', function () {
    $partie = e4Partie($this, e4Campagne([
        'coffres_pieges' => [['salle' => 'entree', 'piege' => 'piege-de-sommeil']],
    ]), [e4Heros('bob', 'Brunhild', 1)]);

    app(CoffresPieges::class)->desamorcer($partie['quete']->fresh(), 'entree');
    e4Choix($this, $partie, 'fouiller_tresor')->assertSuccessful();

    expect(app(MoteurDread::class)->herosSousCondition($partie['autres'][0]->fresh(), 'Endormi'))->toBeFalse()
        ->and(app(MoteurDread::class)->herosSousCondition($partie['heros']->fresh(), 'Endormi'))->toBeFalse();
});

// ---------------------------------------------------------------- 4. Le piège de porte, joué

it('ouvrir la porte A à la main déclenche son piège : la porte B s\'ouvre, le gobelin joue son tour, le piège est dépensé', function () {
    $partie = e4Partie($this, e4Porte(), []);
    $gobelin = InstanceMonstre::where('quete_id', $partie['quete']->id)->firstOrFail();
    $xAvant = (int) $gobelin->position_x;

    // La porte n'est qu'une arête : le héros se tient SUR la case (6, 3), côté entrée, où le piège est posé.
    e4Deplacer($this, $partie, 6, 3)->assertSuccessful();
    e4Choix($this, $partie, 'ouvrir_porte_6_3_e')->assertSuccessful();

    $quete = $partie['quete']->fresh();
    $annonce = Evenement::where('groupe_id', $partie['groupe']->id)->get()
        ->first(fn (Evenement $e) => ($e->payload['type'] ?? null) === 'piege_declenche');

    expect(e4EtatPorte($quete, 6, 3, 'e'))->toBe('ouverte')
        ->and(e4EtatPorte($quete, 3, 1, 's'))->toBe('ouverte')
        ->and(e4EtatPiege($quete, 6, 3))->toBe(MoteurPieges::ETAT_DECLENCHE)
        ->and($annonce?->payload['contexte'] ?? null)->toBe('porte')
        ->and((int) $gobelin->fresh()->position_x)->not->toBe($xAvant);
});

it('un piège de porte DÉSAMORCÉ ne fait rien : la porte s\'ouvre, la porte voisine reste close, le monstre ne joue pas', function () {
    $partie = e4Partie($this, e4Porte(), []);
    $quete = $partie['quete']->fresh();
    $index = collect((array) $quete->carte->grille['pieges'])->search(fn ($p) => (int) $p['x'] === 6 && (int) $p['y'] === 3);
    app(MoteurPieges::class)->changerEtat($quete->carte, (int) $index, MoteurPieges::ETAT_DESARME);

    e4Deplacer($this, $partie, 6, 3)->assertSuccessful();
    e4Choix($this, $partie, 'ouvrir_porte_6_3_e')->assertSuccessful();

    expect(e4EtatPorte($partie['quete'], 6, 3, 'e'))->toBe('ouverte')
        ->and(e4EtatPorte($partie['quete'], 3, 1, 's'))->toBe('fermee');
});

// ---------------------------------------------------------------- 4 bis. La Stalactite et la Hache balancière : la marche continue

it('René, 2026-11-29 : la Stalactite blesse sans arrêter la marche ni finir le tour', function () {
    $partie = e4Partie($this, e4Campagne(['pieges' => [['slug' => 'stalactite', 'x' => 3, 'y' => 4]]]), []);
    e4Deplacer($this, $partie, 5, 4)->assertSuccessful();
    $etat = $partie['quete']->fresh()->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->firstOrFail();
    expect(e4Case($partie['quete'], $partie['heros']))->toBe([5, 4])
        ->and((int) $partie['heros']->fresh()->pv_body)->toBe(29)
        ->and((bool) $etat->a_joue)->toBeFalse()
        ->and(e4EtatPiege($partie['quete'], 3, 4))->not->toBe('cache');

    // Partie d'essai E4 : le journal ne dit le coup qu'UNE fois (le déplacement porte le même payload que l'annonce du piège).
    $evenements = Evenement::where('groupe_id', $partie['groupe']->id)->orderBy('id')->get()
        ->map(fn (Evenement $e) => [(array) $e->payload, 'Albrecht'])->all();
    $textes = array_column((new \App\Partie\JournalCombat)->depuisEvenements($evenements), 'texte');
    expect(count(array_filter($textes, fn ($t) => str_contains($t, 'encaisse −1 PV'))))->toBe(1);
});

it('une Fosse du jeu de base, elle, arrête la marche sur sa case (« their turn immediately ends »)', function () {
    $fosse = e4Partie($this, e4Campagne(['pieges' => [['slug' => 'fosse', 'x' => 3, 'y' => 4]]]), []);
    e4Deplacer($this, $fosse, 5, 4)->assertSuccessful();
    expect(e4Case($fosse['quete'], $fosse['heros']))->toBe([3, 4]);
});

it('René, 2026-11-29 : la Hache balancière frappe au passage et la marche continue', function () {
    $partie = e4Partie($this, e4Campagne(['pieges' => [['slug' => 'hache-balanciere', 'x' => 3, 'y' => 4]]]), []);
    // Tous les dés à 1 : deux pas — et deux crânes à la hache (1 = crâne), donc −2 PV.
    e4Deplacer($this, $partie, 4, 4, 1)->assertSuccessful();
    expect(e4Case($partie['quete'], $partie['heros']))->toBe([4, 4])
        ->and((int) $partie['heros']->fresh()->pv_body)->toBe(28);
});

it('partie d\'essai E4 : en classique, pas de fouille de MEUBLE — le coffre se fouille par le trésor de la salle (et son piège part)', function () {
    $partie = e4Partie($this, e4Campagne(['mobilier' => [['slug' => 'coffre', 'x' => 5, 'y' => 4, 'rotation' => 0]]]), []);
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->update(['position_x' => 4, 'position_y' => 4]);

    Cache::forget(GenererMenu::cleDuHeros($partie['groupe'], $partie['heros']));
    $ids = collect($this->getJson("/api/groupes/{$partie['code']}/menu")->assertOk()->json('menu.options'))->pluck('id');
    expect($ids->filter(fn ($id) => str_starts_with((string) $id, 'fouiller_mobilier_'))->values()->all())->toBe([])
        ->and($ids)->toContain('fouiller_tresor');
});

// ---------------------------------------------------------------- 5. Les chausse-trappes cachées, jouées

it('un héros qui marche sur une chausse-trappe cachée : un dé de combat SANS bouclier blanc arrête le pas sur la case, sans dégât', function () {
    $partie = e4Partie($this, e4Campagne(['pieges' => [['slug' => 'chausse-trappes-cachees', 'x' => 3, 'y' => 4]]]), []);

    // Tous les dés valent 1 : deux points de mouvement, et le dé de combat sur la case piégée est un crâne.
    e4Deplacer($this, $partie, 4, 4, 1)->assertSuccessful();

    $annonce = Evenement::where('groupe_id', $partie['groupe']->id)->get()
        ->first(fn (Evenement $e) => ($e->payload['type'] ?? null) === 'piege_declenche' && ($e->payload['contexte'] ?? null) === 'pas');

    expect(e4Case($partie['quete'], $partie['heros']))->toBe([3, 4])
        ->and($annonce?->payload['arret'] ?? null)->toBeTrue()
        ->and((int) $partie['heros']->fresh()->pv_body)->toBe(30)
        ->and(collect((array) $partie['quete']->fresh()->carte->grille['chausse_trappes'])->where('cachee', true)->count())->toBe(1);
});

it('partie d\'essai E4 : une chausse-trappe qui arrête le héros finit son MOUVEMENT — il garde son action, plus ses points', function () {
    $partie = e4Partie($this, e4Campagne(['pieges' => [['slug' => 'chausse-trappes-cachees', 'x' => 3, 'y' => 4]]]), []);
    // Des 6 partout sauf le dé de combat : 12 points, et la chausse-trappe ne laisse pas passer (pas de bouclier blanc sur 6).
    e4Deplacer($this, $partie, 5, 4, 6)->assertSuccessful();
    $etat = $partie['quete']->fresh()->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->firstOrFail();
    expect(e4Case($partie['quete'], $partie['heros']))->toBe([3, 4])
        ->and((int) $etat->deplacement_restant)->toBe(0)
        ->and((bool) $etat->a_agi)->toBeFalse()
        ->and((bool) $etat->a_joue)->toBeFalse();
});

it('un bouclier blanc sur la chausse-trappe cachée laisse le pas CONTINUER, et la tuile cachée reste cachée après le pas', function () {
    $partie = e4Partie($this, e4Campagne(['pieges' => [['slug' => 'chausse-trappes-cachees', 'x' => 3, 'y' => 4]]]), []);

    // Tous les dés valent 4 : un bouclier blanc sur la case piégée, le pas poursuit jusqu'à (4, 4).
    e4Deplacer($this, $partie, 4, 4, 4)->assertSuccessful();

    $annonce = Evenement::where('groupe_id', $partie['groupe']->id)->get()
        ->first(fn (Evenement $e) => ($e->payload['type'] ?? null) === 'piege_declenche' && ($e->payload['contexte'] ?? null) === 'pas');

    expect(e4Case($partie['quete'], $partie['heros']))->toBe([4, 4])
        ->and($annonce?->payload['arret'] ?? null)->toBeFalse()
        ->and(collect((array) $partie['quete']->fresh()->carte->grille['chausse_trappes'])->where('cachee', true)->count())->toBe(1);
});

it('un monstre ne déclenche JAMAIS une chausse-trappe cachée ; une chausse-trappe posée par un héros, elle, l\'arrête — l\'Éthéré la traverse', function () {
    $partie = e4Partie($this, e4Campagne(['pieges' => [['slug' => 'chausse-trappes-cachees', 'x' => 4, 'y' => 4]]]), []);
    $quete = $partie['quete']->fresh();

    // Une tuile POSÉE par un héros, sur la même case, pour le même trajet : elle arrête la figure qui n'est pas Éthérée.
    $grille = (array) $quete->carte->grille;
    $grille['chausse_trappes'] = [...(array) $grille['chausse_trappes'], ['x' => 4, 'y' => 4]];
    $quete->carte->update(['grille' => $grille]);
    $quete = $quete->fresh();

    $gobelin = new InstanceMonstre(['position_x' => 3, 'position_y' => 4]);
    $gobelin->setRelation('monstre', Monstre::where('nom_base', 'Gobelin')->firstOrFail());
    $spectre = new InstanceMonstre(['position_x' => 3, 'position_y' => 4]);
    $spectre->setRelation('monstre', Monstre::where('nom_base', 'Spectre')->firstOrFail());

    app()->instance(LanceurDes::class, new LanceurDeterministe(array_fill(0, 40, 1)));
    $trajet = new ReflectionMethod(ResolveurTour::class, 'trajetDeLaMarche');
    $chemin = [['x' => 4, 'y' => 4], ['x' => 5, 'y' => 4], ['x' => 6, 'y' => 4]];
    $grilleJeu = FabriqueGrille::pour($quete);

    $arriveeGobelin = $trajet->invoke(app(ResolveurTour::class), $quete, $gobelin, $grilleJeu, $grilleJeu, $chemin, true)['arrivee'];
    $arriveeSpectre = $trajet->invoke(app(ResolveurTour::class), $quete, $spectre, $grilleJeu, $grilleJeu, $chemin, true)['arrivee'];

    // Le gobelin s'arrête sur la tuile posée par le héros ; l'Éthéré passe au-delà.
    expect($arriveeGobelin)->toBe(['x' => 4, 'y' => 4])
        ->and($arriveeSpectre)->not->toBe(['x' => 4, 'y' => 4]);

    // La tuile CACHÉE, elle, ne retient pas la figure qui n'a pas la tuile posée : un trajet sans tuile posée passe.
    $grille['chausse_trappes'] = array_values(array_filter((array) $grille['chausse_trappes'], fn (array $t) => ($t['cachee'] ?? false) === true));
    $quete->carte->update(['grille' => $grille]);
    $quete = $quete->fresh();
    $grilleJeu = FabriqueGrille::pour($quete);

    expect($trajet->invoke(app(ResolveurTour::class), $quete, $gobelin, $grilleJeu, $grilleJeu, $chemin, true)['arrivee'])
        ->not->toBe(['x' => 4, 'y' => 4]);
});
