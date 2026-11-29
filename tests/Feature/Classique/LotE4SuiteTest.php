<?php

declare(strict_types=1);

use App\Engine\Des\LanceurDes;
use App\Engine\Des\LanceurDeterministe;
use App\Engine\MotsClesQuete;
use App\Jobs\GenererMenu;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\GroupeMercenaire;
use App\Models\InstanceMonstre;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CatalogueConstructeur;
use App\Partie\Classique\Escorte;
use App\Partie\Classique\NotesDeQuete;
use App\Partie\Classique\Portails;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\MoteurMobilier;
use App\Partie\ResolveurTour;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\ConditionSeeder;
use Database\Seeders\MercenaireSeeder;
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
 * LE LOT E4 SUITE (2026-11-29) — cinq lignes de livret jouées, PAR LA VRAIE ROUTE (une quête construite démarrée par
 * `POST /api/classique`, des choix par `POST /api/groupes/{code}/choix`) :
 *   1. les figures qu'un miroir laisse passer une fois qu'un héros l'a franchi (*Rise of the Dread Moon* q. 7 G) ;
 *   2. Frayeur sur CHAQUE héros sans Charme lunaire, à sa première entrée (q. 7 D) ;
 *   3. le meuble porté sur une case choisie, à la tentative de fouille (*First Light* q. 7) ;
 *   4. la tombe qui glisse quand la salle est vidée, et la sortie qui n'existe qu'à partir de là (*Wizards of Morcar* q. 7-8 D) ;
 *   5. le prospecteur escorté : porté par le héros qui le libère, et la condition « est là » (*Mage of the Mirror* q. 5 A).
 * Plateau et héros INVENTÉS (`DocumentExemple`). Les jets sont déterministes (un d6 par dé lancé).
 * Isolement : une quête sans document construit n'a ni note, ni passage de figure, ni escorte.
 */

beforeEach(function () {
    $this->seed([ClasseHerosSeeder::class, ConditionSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class,
        TerrainSeeder::class, ObjetSeeder::class, SortSeeder::class, SortDreadSeeder::class, MercenaireSeeder::class]);
});

/**
 * La campagne d'essai, UNE quête, sans rien de l'exemple sauf le plateau et la salle de départ ; la porte entre `entree` et
 * `galerie` est OUVERTE (un héros y passe à pied). `$quete` remplace ce qu'il faut.
 *
 * @param  array<string, mixed>  $quete
 * @return array<string, mixed>
 */
function lotSuiteCampagne(array $quete = []): array
{
    $campagne = DocumentExemple::campagne();
    $campagne['prerequis_heros'] = [];
    $campagne['quetes'][0] = array_replace($campagne['quetes'][0], [
        'monstres' => [], 'pieges' => [], 'terrain' => [], 'mobilier' => [], 'blocs' => [], 'notes' => [],
        'portes' => [['x' => 6, 'y' => 3, 'cote' => 'e', 'type' => 'normale', 'ouverte' => true]],
        'fin' => ['type' => 'sortir', 'libelle' => 'Ressortir.'],
    ], $quete);

    return $campagne;
}

function lotSuiteCodes(array $campagne): array
{
    return array_column(app(ValidationCampagne::class)->valider($campagne), 'code');
}

function lotSuiteHeros(string $pseudo, string $nom, string $classe = 'nain'): Personnage
{
    $compte = connecterJoueur($pseudo);

    return Personnage::create([
        'joueur_id' => $compte->id, 'nom' => $nom, 'classe' => $classe, 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 30, 'pv_body' => 30, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
}

/**
 * Le héros fonde le groupe et ouvre la quête 1 (`POST /api/classique`, puis `POST /quetes`).
 *
 * @return array{code: string, groupe: Groupe, quete: Quete, heros: Personnage}
 */
function lotSuitePartie(object $test, array $campagne, ?Personnage $heros = null): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $heros ??= lotSuiteHeros('alice', 'Albrecht', 'barbare');
    $code = $test->postJson('/api/classique', ['nom' => 'Les Escorteurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $heros->id])
        ->assertCreated()->json('groupe.identifiant');
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();

    $groupe = Groupe::where('identifiant', $code)->firstOrFail();

    return [
        'code' => $code, 'groupe' => $groupe, 'heros' => $heros,
        'quete' => Quete::findOrFail($groupe->refresh()->quete_courante_id),
    ];
}

/** Une option du menu, choisie par la vraie route ; `$des` : la suite des d6 (à défaut, des 1 : des crânes, aucune rupture). */
function lotSuiteChoix(object $test, array $partie, string $option, array $parametres = [], array $des = []): \Illuminate\Testing\TestResponse
{
    app()->instance(LanceurDes::class, new LanceurDeterministe($des === [] ? array_fill(0, 200, 1) : $des));
    Cache::forget(GenererMenu::cleDuHeros($partie['groupe'], $partie['heros']));
    $test->getJson("/api/groupes/{$partie['code']}/menu")->assertOk();

    return $test->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => $option, 'parametres' => $parametres]);
}

/** Le héros se déplace par la route jusqu'à (x, y), avec des d6 de `$valeur` (un trajet exact). */
function lotSuiteDeplacer(object $test, array $partie, int $x, int $y, int $valeur = 6): \Illuminate\Testing\TestResponse
{
    return lotSuiteChoix($test, $partie, 'se_deplacer', ['x' => $x, 'y' => $y], array_fill(0, 80, $valeur));
}

/** Tous les événements `note_de_quete` du groupe, à plat : chaque effet joué, avec son repère. @return list<array<string, mixed>> */
function lotSuiteNotes(object $test, array $partie): array
{
    return Evenement::where('groupe_id', $partie['groupe']->id)->get()
        ->filter(fn (Evenement $e) => ($e->payload['type'] ?? null) === 'note_de_quete')
        ->flatMap(fn (Evenement $e) => array_map(fn (array $effet) => [...$effet, 'repere' => $e->payload['repere'] ?? null],
            (array) ($e->payload['effets'] ?? [])))
        ->values()->all();
}

/** La première annonce d'un type donné, ou `null`. */
function lotSuiteAnnonce(object $test, array $partie, string $type): ?array
{
    return Evenement::where('groupe_id', $partie['groupe']->id)->get()
        ->first(fn (Evenement $e) => ($e->payload['type'] ?? null) === $type)?->payload;
}

// ─── 1. Le miroir que franchissent les figures ─────────────────────────────────────────────────────────────────────

/** Deux salles SÉPARÉES (pas de porte entre elles) ; un miroir relie l'entrée à la réserve ; un gobelin est posé dans l'entrée. */
function lotSuiteMiroir(array $passage = [], array $extra = []): array
{
    return lotSuiteCampagne(array_replace([
        'salles_ouvertes' => ['entree', 'reserve'],
        'portes' => [],
        'monstres' => [['slug' => 'gobelin', 'x' => 4, 'y' => 2]],
        'regles' => ['passages' => [array_replace(['a' => ['x' => 6, 'y' => 3], 'b' => ['x' => 14, 'y' => 3],
            'miroir' => true, 'franchissent_monstres' => ['gobelin']], $passage)]],
    ], $extra));
}

it('la validation : un miroir franchissable par des figures nomme des figures du catalogue, et seul un miroir s\'y prête', function () {
    expect(lotSuiteCodes(lotSuiteMiroir()))->toBe([]);

    expect(lotSuiteCodes(lotSuiteMiroir(['miroir' => false])))->toContain('valeur_invalide');
    expect(lotSuiteCodes(lotSuiteMiroir(['franchissent_monstres' => ['figure-inventee']])))->toContain('catalogue_inconnu');
    expect(lotSuiteCodes(lotSuiteMiroir(['franchissent_monstres' => []])))->toContain('type_invalide');
});

it('le miroir, passé par un héros, laisse ensuite le gobelin le traverser : il entre au bout de l\'entrée et ressort dans la réserve', function () {
    $partie = lotSuitePartie($this, lotSuiteMiroir());
    $gobelin = InstanceMonstre::where('quete_id', $partie['quete']->id)->firstOrFail();
    $quete = $partie['quete'];

    // Avant le franchissement, le miroir est fermé à la figure : aucune traversée n'est jouée, même hors de portée.
    expect(Portails::miroirsOuvertsPour($quete->fresh(), $gobelin->fresh()))->toBe([]);

    // Le héros se tient sur le bout `a` (état de départ posé pour le test), avec un pas : il prend le miroir par la route.
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)
        ->update(['position_x' => 6, 'position_y' => 3, 'a_deplace' => false, 'deplacement_restant' => 5]);
    lotSuiteChoix($this, $partie, 'passage_0')->assertSuccessful();

    expect($quete->fresh()->drapeaux['_franchissements'][0] ?? [])->toContain($partie['heros']->id)
        ->and(Portails::miroirsOuvertsPour($quete->fresh(), $gobelin->fresh()))->toHaveCount(1);

    // Le héros quitte le bout `b` pour le laisser libre, puis Zargon joue : le gobelin, hors de portée par le chemin, passe.
    lotSuiteDeplacer($this, $partie, 15, 3)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'attendre')->assertSuccessful();

    $annonce = lotSuiteAnnonce($this, $partie, 'miroir_monstre');
    expect($annonce)->not->toBeNull()
        ->and($annonce['x'] ?? null)->toBe(14)->and($annonce['y'] ?? null)->toBe(3)
        ->and((int) $gobelin->fresh()->position_x)->toBe(14)->and((int) $gobelin->fresh()->position_y)->toBe(3);
});

it('un miroir qu\'aucun héros n\'a franchi reste fermé : la figure ne le prend pas', function () {
    $partie = lotSuitePartie($this, lotSuiteMiroir());
    $gobelin = InstanceMonstre::where('quete_id', $partie['quete']->id)->firstOrFail();
    $xAvant = (int) $gobelin->position_x;

    lotSuiteChoix($this, $partie, 'attendre')->assertSuccessful();

    // Le gobelin marche vers le héros dans l'entrée (chemin normal) ; il ne traverse pas le miroir.
    expect(lotSuiteAnnonce($this, $partie, 'miroir_monstre'))->toBeNull()
        ->and((int) $gobelin->fresh()->position_x)->toBeLessThan(14)
        ->and((int) $gobelin->fresh()->position_x)->not->toBe($xAvant + 100);
});

// ─── 2. La Frayeur à chaque héros ──────────────────────────────────────────────────────────────────────────────────

/** La statue de la galerie : Frayeur à chaque héros sans Charme lunaire, à sa première entrée. */
function lotSuiteStatue(string $sort = 'frayeur'): array
{
    return [['repere' => 'P', 'par_heros' => true,
        'quand' => ['declencheur' => 'entree', 'cible' => ['salle' => 'galerie'], 'sauf_porte' => 'charme-lunaire'],
        'alors' => [['effet' => 'lancer_sort_sur_heros', 'sort' => $sort]]]];
}

it('Frayeur à CHAQUE héros : le héros sans Charme lunaire subit Frayeur à sa première entrée dans la galerie, une seule fois', function () {
    $partie = lotSuitePartie($this, lotSuiteCampagne(['notes' => lotSuiteStatue()]));
    $quete = $partie['quete'];

    // Le héros se tient devant la porte (état de départ posé pour le test) : un seul pas, et des 1 partout — le jet de rupture
    // de la Frayeur, lancé dans le même pas, ne rompt pas le sort.
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)
        ->update(['position_x' => 6, 'position_y' => 3, 'a_deplace' => false, 'deplacement_restant' => 5]);
    lotSuiteDeplacer($this, $partie, 7, 3, 1)->assertSuccessful();

    $frayeurs = array_values(array_filter(lotSuiteNotes($this, $partie), fn (array $e) => ($e['effet'] ?? null) === 'lancer_sort_sur_heros'));
    expect($frayeurs)->toHaveCount(1)
        ->and($frayeurs[0]['sort'] ?? null)->toBe('Frayeur')
        ->and($frayeurs[0]['resultats'][0]['cible']['personnage_id'] ?? null)->toBe($partie['heros']->id)
        ->and($frayeurs[0]['resultats'][0]['effet_applique'] ?? null)->toBeTrue()
        ->and($frayeurs[0]['resultats'][0]['condition'] ?? null)->toBe('Apeuré')
        ->and(data_get($quete->fresh()->drapeaux, '_notes_par_heros.0', []))->toContain($partie['heros']->id);

    // Il sort, revient : il a déjà subi Frayeur, pas de second sort.
    lotSuiteChoix($this, $partie, 'attendre')->assertSuccessful();
    lotSuiteDeplacer($this, $partie, 6, 3, 1)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'attendre')->assertSuccessful();
    lotSuiteDeplacer($this, $partie, 7, 3, 1)->assertSuccessful();

    expect(array_values(array_filter(lotSuiteNotes($this, $partie), fn (array $e) => ($e['effet'] ?? null) === 'lancer_sort_sur_heros')))
        ->toHaveCount(1);
});

it('Frayeur ne touche pas le héros qui porte le Charme lunaire : la note « sauf s\'il porte » ne joue pas pour lui', function () {
    $heros = lotSuiteHeros('alice', 'Albrecht', 'barbare');
    $charme = app(CatalogueConstructeur::class)->index('objets')['charme-lunaire'];
    $heros->inventaire()->create(['objet_id' => $charme->id, 'emplacement' => 'sac', 'quantite' => 1]);

    $partie = lotSuitePartie($this, lotSuiteCampagne(['notes' => lotSuiteStatue()]), $heros);
    lotSuiteDeplacer($this, $partie, 7, 3)->assertSuccessful();

    expect(array_values(array_filter(lotSuiteNotes($this, $partie), fn (array $e) => ($e['effet'] ?? null) === 'lancer_sort_sur_heros')))
        ->toBeEmpty();
});

it('la validation : Frayeur (contrôle à rupture par Mind) passe, un sort d\'invocation est refusé, une note « par héros » ne se déclenche que par une entrée', function () {
    expect(lotSuiteCodes(lotSuiteCampagne(['notes' => lotSuiteStatue()])))->toBe([]);
    expect(lotSuiteCodes(lotSuiteCampagne(['notes' => lotSuiteStatue('invocation-dorques')])))->toContain('valeur_invalide');

    $parTresor = lotSuiteStatue();
    $parTresor[0]['quand'] = ['declencheur' => 'fouille_tresor', 'cible' => ['salle' => 'galerie']];
    expect(lotSuiteCodes(lotSuiteCampagne(['notes' => $parTresor])))->toContain('valeur_invalide');

    $avecUneFois = lotSuiteStatue();
    $avecUneFois[0]['une_fois'] = true;
    expect(lotSuiteCodes(lotSuiteCampagne(['notes' => $avecUneFois])))->toContain('valeur_invalide');
});

// ─── 3. Le meuble porté sur une case choisie ───────────────────────────────────────────────────────────────────────

/** La table de l'entrée (3×2, en (4, 4)) ; la tentative de fouille de l'entrée la porte en (4, 3). */
function lotSuiteChaise(array $extra = []): array
{
    return lotSuiteCampagne(array_replace([
        'monstres' => [['slug' => 'gobelin', 'x' => 2, 'y' => 2]],
        'mobilier' => [['slug' => 'trone', 'x' => 4, 'y' => 4, 'rotation' => 0]],
        'notes' => [['repere' => 'CH', 'quand' => ['declencheur' => 'fouille_zone_tentee', 'cible' => ['salle' => 'entree']],
            'alors' => [['effet' => 'deplacer_meuble', 'mobilier' => 0, 'x' => 4, 'y' => 3]]]],
    ], $extra));
}

it('la validation : un meuble porté sur une case choisie reste dans sa salle, sur des cases libres, et ne reste pas sur place', function () {
    expect(lotSuiteCodes(lotSuiteChaise()))->toBe([]);
    expect(lotSuiteCodes(lotSuiteChaise(['monstres' => [['slug' => 'gobelin', 'x' => 4, 'y' => 3]]])))->toContain('case_partagee');

    $hors = lotSuiteChaise();
    $hors['quetes'][0]['notes'][0]['alors'][0]['x'] = 7;
    $hors['quetes'][0]['notes'][0]['alors'][0]['y'] = 2;
    expect(lotSuiteCodes($hors))->toContain('mobilier_hors_salle');

    $surPlace = lotSuiteChaise();
    $surPlace['quetes'][0]['notes'][0]['alors'][0]['x'] = 4;
    $surPlace['quetes'][0]['notes'][0]['alors'][0]['y'] = 4;
    expect(lotSuiteCodes($surPlace))->toContain('valeur_invalide');
});

it('la tentative de fouille, réussie ou non, porte le meuble sur la case choisie — la chaise de la quête 7', function () {
    $partie = lotSuitePartie($this, lotSuiteChaise());
    $quete = $partie['quete'];

    // Un jeu de dés tout en « 1 » : la fouille échoue. La tentative compte quand même.
    lotSuiteChoix($this, $partie, 'fouiller', [], array_fill(0, 40, 1))->assertSuccessful();

    $meuble = $quete->fresh()->carte->grille['mobilier'][0];
    expect([(int) $meuble['x'], (int) $meuble['y']])->toBe([4, 3]);

    $note = collect(lotSuiteNotes($this, $partie))->first(fn (array $e) => ($e['effet'] ?? null) === 'deplacer_meuble');
    expect($note['glisse'] ?? null)->toBeTrue()->and($note['vers'] ?? null)->toBe(['x' => 4, 'y' => 3]);
});

it('la case choisie occupée au moment de la fouille : le meuble reste où il est, et la note reste armée pour la prochaine fois', function () {
    $partie = lotSuitePartie($this, lotSuiteChaise());
    $quete = $partie['quete'];

    // Une figure entre-temps sur la case d'arrivée (4, 3) : la figure posée en (2, 2) y est menée par l'état de la quête.
    InstanceMonstre::where('quete_id', $quete->id)->firstOrFail()->update(['position_x' => 4, 'position_y' => 3]);

    lotSuiteChoix($this, $partie, 'fouiller', [], array_fill(0, 40, 1))->assertSuccessful();

    $meuble = $quete->fresh()->carte->grille['mobilier'][0];
    $note = collect(lotSuiteNotes($this, $partie))->first(fn (array $e) => ($e['effet'] ?? null) === 'deplacer_meuble');
    expect([(int) $meuble['x'], (int) $meuble['y']])->toBe([4, 4])
        ->and($note['glisse'] ?? null)->toBeFalse()
        ->and($note['raison'] ?? null)->toBe('case_occupee')
        ->and($quete->fresh()->notes_jouees ?? [])->not->toContain(0);
});

// ─── 4. La tombe qui glisse, et la sortie qui n'existe qu'à partir de là ──────────────────────────────────────────

/** La galerie : un gobelin (la seule figure de la salle), une tombe (3×2) en (8, 4), une sortie cachée jusqu'au drapeau. */
function lotSuiteTombe(): array
{
    return lotSuiteCampagne([
        'salles_ouvertes' => ['entree', 'galerie', 'crypte'],
        'monstres' => [['slug' => 'gobelin', 'x' => 7, 'y' => 2]],
        'mobilier' => [['slug' => 'tombeau', 'x' => 8, 'y' => 4, 'rotation' => 0]],
        'sortie' => ['type' => 'escalier', 'x' => 3, 'y' => 10, 'cachee_jusqua' => 'tombe_glissee'],
        'notes' => [['repere' => 'T', 'quand' => ['declencheur' => 'salle_videe', 'cible' => ['salle' => 'galerie']],
            'alors' => [['effet' => 'glisser_meuble', 'mobilier' => 0, 'direction' => 'n'], ['effet' => 'drapeau', 'nom' => 'tombe_glissee']]]],
    ]);
}

it('la tombe glisse vers le nord quand la salle est vidée, et l\'escalier de la sortie n\'existe qu\'à partir de là', function () {
    $partie = lotSuitePartie($this, lotSuiteTombe());
    $quete = $partie['quete'];
    $gobelin = InstanceMonstre::where('quete_id', $quete->id)->firstOrFail();

    expect($quete->fresh()->sortieCachee())->toBeTrue()->and($quete->fresh()->sortieDuDonjon()['cases'])->toBe([]);

    // Le héros se tient devant la porte (état posé pour le test), entre dans la galerie d'un pas, se met au sud du gobelin,
    // et le frappe avec des crânes : la salle est vide.
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)
        ->update(['position_x' => 6, 'position_y' => 3, 'a_deplace' => false, 'deplacement_restant' => 5]);
    lotSuiteDeplacer($this, $partie, 7, 3, 1)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'attaquer', ['cible_id' => $gobelin->id])->assertSuccessful();

    $tombe = $quete->fresh()->carte->grille['mobilier'][0];
    expect($gobelin->fresh()->etat)->not->toBe('actif')
        ->and([(int) $tombe['x'], (int) $tombe['y']])->toBe([8, 3])
        ->and($quete->fresh()->sortieCachee())->toBeFalse()
        ->and($quete->fresh()->sortieDuDonjon()['cases'])->not->toBe([]);
});

it('la validation : la sortie cachée est nommée par un drapeau que la quête pose', function () {
    expect(lotSuiteCodes(lotSuiteTombe()))->toBe([]);

    $sansNote = lotSuiteTombe();
    $sansNote['quetes'][0]['notes'] = [];
    expect(lotSuiteCodes($sansNote))->toContain('drapeau_jamais_pose');
});

// ─── 5. Le prospecteur escorté ─────────────────────────────────────────────────────────────────────────────────────

/** La galerie : le prospecteur captif en (7, 4) ; un coffre en (8, 4) ; la note de la salle A (le lunarium, s'il est là). */
function lotSuiteProspecteur(array $extra = []): array
{
    return lotSuiteCampagne(array_replace([
        'captif' => ['mercenaire' => 'le-prospecteur', 'x' => 7, 'y' => 4, 'persiste' => true],
        'mobilier' => [['slug' => 'coffre', 'x' => 8, 'y' => 4, 'rotation' => 0]],
        'notes' => [['repere' => 'PR', 'quand' => ['declencheur' => 'fouille_tresor', 'cible' => ['salle' => 'galerie'], 'si_escorte' => 'le-prospecteur'],
            'alors' => [['effet' => 'objet', 'slug' => 'lunarium']]]],
    ], $extra));
}

it('la validation : le captif ESCORTÉ est un captif de quête, et « est porté » ne se nomme que pour un escorté', function () {
    expect(lotSuiteCodes(lotSuiteProspecteur()))->toBe([]);

    $figurine = lotSuiteProspecteur();
    $figurine['quetes'][0]['notes'][0]['quand']['si_escorte'] = 'gobelin';
    expect(lotSuiteCodes($figurine))->toContain('valeur_invalide');
});

it('le prospecteur libéré par un héros est PORTÉ par lui, et la fouille du trésor de la salle lui donne le lunarium', function () {
    $partie = lotSuitePartie($this, lotSuiteProspecteur());
    $captif = GroupeMercenaire::where('groupe_id', $partie['groupe']->id)->firstOrFail();

    // Sans le prospecteur porté, la note ne joue pas : la fouille tire la carte ordinaire, pas le lunarium.
    lotSuiteDeplacer($this, $partie, 7, 3)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'liberer_'.$captif->id)->assertSuccessful();

    $captif->refresh();
    expect($captif->etat)->toBe('porte')->and((int) $captif->recruteur_personnage_id)->toBe($partie['heros']->id);

    // Le héros se place à côté du coffre, et fouille le trésor : la note joue, et le lunarium entre dans son sac.
    lotSuiteDeplacer($this, $partie, 8, 3)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'fouiller_tresor')->assertSuccessful();

    expect(collect(lotSuiteNotes($this, $partie))->contains(fn (array $e) => ($e['effet'] ?? null) === 'objet' && ($e['objet']['nom'] ?? null) === 'Lunarium'))->toBeTrue()
        ->and(\App\Partie\Classique\PorteurObjet::porte($partie['heros']->fresh(), 'lunarium'))->toBeTrue();
});

it('sans prospecteur porté, la fouille du trésor ne donne pas le lunarium', function () {
    $partie = lotSuitePartie($this, lotSuiteProspecteur());
    lotSuiteDeplacer($this, $partie, 8, 3)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'fouiller_tresor')->assertSuccessful();

    expect(\App\Partie\Classique\PorteurObjet::porte($partie['heros']->fresh(), 'lunarium'))->toBeFalse();
});

it('le porteur qui tombe sans case propre emmène le prospecteur hors de la campagne : il est vaincu, et le journal le dit', function () {
    $partie = lotSuitePartie($this, lotSuiteProspecteur());
    $captif = GroupeMercenaire::where('groupe_id', $partie['groupe']->id)->firstOrFail();
    lotSuiteDeplacer($this, $partie, 7, 3)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'liberer_'.$captif->id)->assertSuccessful();

    // Il suit le groupe : à la quête suivante, sans case de cette quête.
    $captif->update(['position_x' => null, 'position_y' => null]);
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->update(['tombe' => true]);

    app(ResolveurTour::class);
    $reprise = new ReflectionMethod(ResolveurTour::class, 'reprendreCaptifsPortes');
    $reprise->setAccessible(true);
    $payloads = $reprise->invoke(app(ResolveurTour::class), $partie['groupe'], $partie['quete']->fresh());

    expect($captif->fresh()->etat)->toBe('vaincu')
        ->and(collect($payloads)->pluck('type')->all())->toBe(['captif_perdu']);
});

it('le prospecteur qui suit le groupe à la quête suivante reste PORTÉ : la condition « est là » tient, un porteur tombé ne la tient plus', function () {
    $partie = lotSuitePartie($this, lotSuiteProspecteur());
    $captif = GroupeMercenaire::where('groupe_id', $partie['groupe']->id)->firstOrFail();
    lotSuiteDeplacer($this, $partie, 7, 3)->assertSuccessful();
    lotSuiteChoix($this, $partie, 'liberer_'.$captif->id)->assertSuccessful();

    $escorte = app(Escorte::class);
    $quete = $partie['quete']->fresh();
    expect($escorte->porte($quete, 'le-prospecteur'))->toBeTrue();

    // Fin de quête avec « persiste » : il reste porté, sans case, et offert au groupe.
    $escorte->congedierEnFinDeQuete($quete);
    $captif->refresh();
    expect($captif->etat)->toBe('porte')->and((bool) $captif->offert)->toBeTrue()->and($captif->position_x)->toBeNull();

    // Son porteur tombé dans la quête suivante : il n'est plus avec les héros.
    $partie['quete']->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->update(['tombe' => true]);
    expect($escorte->porte($quete->fresh(), 'le-prospecteur'))->toBeFalse();
});

// ─── Isolement : une quête SANS document construit ne reçoit rien de ce lot ───────────────────────────────────────

it('isolement : une quête sans document construit ignore la tentative de fouille, le miroir des figures et le prospecteur', function () {
    $quete = new Quete();

    expect($quete->estConstruite())->toBeFalse()
        ->and(app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::FOUILLE_ZONE_TENTEE, ['salle' => 0]))->toBe([])
        ->and(app(NotesDeQuete::class)->attend($quete, MotsClesQuete::FOUILLE_ZONE_TENTEE, ['salle' => 0]))->toBeFalse()
        ->and(Portails::miroirsOuvertsPour($quete, new InstanceMonstre()))->toBe([])
        ->and(app(Escorte::class)->porte($quete, 'le-prospecteur'))->toBeFalse();
});

it('isolement : le déplacement d\'un meuble ne sort pas d\'une quête construite, et la glissade garde son comportement', function () {
    $mobilier = app(MoteurMobilier::class);
    $quete = new Quete();

    // Sans carte, aucune case : le déplacement est refusé en le nommant, sans rien écrire.
    expect($mobilier->raisonDeplacement($quete, 0, 4, 3))->toBe('introuvable')
        ->and($mobilier->deplacer($quete, 0, 4, 3)['glisse'])->toBeFalse();
});
