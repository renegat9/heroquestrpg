<?php

declare(strict_types=1);

use App\Engine\MotsClesQuete;
use App\Models\Groupe;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Aleatoire\PrngLineaire;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CatalogueConstructeur;
use App\Partie\Classique\NotesDeQuete;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\DemarreurQuete;
use App\Partie\Fouille\DeckFouille;
use App\Partie\Marche\PhaseMarche;
use App\Partie\MoteurPortes;
use App\Partie\RangementObjet;
use App\Partie\ResolveurTour;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LES CLÉS ET OBJETS DE QUÊTE DES LIVRETS — lot E3 (2026-11-28). Onze objets ajoutés à `ObjetSeeder` (clés, Charme lunaire,
 * Amulette étoilée, Trousseau de clés, Carte de Glordrin), sourcés dans les livrets (pages imprimées, commentaire du seeder).
 * Ce fichier prouve, pour ces onze objets : qu'ils sont publiés au catalogue du constructeur, qu'une porte à clé s'ouvre avec la bonne clé (par
 * les routes, puis par le service), que rien ne les vend ni ne les tire d'un coffre RPG, et qu'un objet de quête quitte le
 * sac à la fin de la quête tandis que l'Amulette et le Charme, eux, restent.
 *
 * Plateau et quête : ceux de `DocumentExemple`, INVENTÉS. La porte 0 est le bord commun d'`entree` et de `galerie`, en
 * (6, 3) côté est ; le héros se tient contre elle, en (6, 3).
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, ObjetSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class]);
});

/** La campagne d'exemple, avec la porte 0 de la quête 1 verrouillée par `$verrou` (si donné) et ces notes. */
function e3Campagne(?array $verrou = null, array $notes = []): array
{
    $campagne = DocumentExemple::campagne();
    if ($verrou !== null) {
        $campagne['quetes'][0]['portes'][0]['verrou'] = $verrou;
    }
    if ($notes !== []) {
        $campagne['quetes'][0]['notes'] = $notes;
    }

    return $campagne;
}

/** Une partie jouée sur cette campagne, le héros contre la porte 0 : `['code', 'groupe', 'quete', 'heros']`. */
function e3Partie(object $test, array $campagne): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $alice = connecterJoueur('alice');
    $heros = Personnage::create([
        'joueur_id' => $alice->id, 'nom' => 'Albrecht', 'classe' => 'barbare', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $heros->id])
        ->assertCreated()->json('groupe.identifiant');
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();
    $quete = Quete::findOrFail($groupe->refresh()->quete_courante_id);
    $quete->etatsPersonnages()->update(['position_x' => 6, 'position_y' => 3]);

    return ['code' => $code, 'groupe' => $groupe, 'quete' => $quete, 'heros' => $heros];
}

/** Les options du menu du héros, relues sans le cache. */
function e3Options(object $test, Groupe $groupe, Personnage $heros): \Illuminate\Support\Collection
{
    Cache::forget(\App\Jobs\GenererMenu::cleDuHeros($groupe, $heros));

    return collect($test->getJson("/api/groupes/{$groupe->identifiant}/menu")->assertOk()->json('menu.options'));
}

/**
 * Les onze objets du lot : nom, slug attendu, boîte, et s'il quitte le sac à la fin de la quête. Les clés (et le Trousseau)
 * sont `objet_de_quete` ; l'Amulette, le Charme et la Carte de Glordrin traversent les quêtes, donc non.
 */
function e3Objets(): array
{
    return [
        'Clé de cristal' => ['cle-de-cristal', 'horreur_des_glaces', true],
        // Slugs DÉRIVÉS de `Str::slug()` : l'apostrophe disparaît (« Clé d'or » → `cle-dor`), comme dans « Fiole d'onguent ».
        "Clé d'onyx" => ['cle-donyx', 'spirit_queen', true],
        'Clé de cuivre' => ['cle-de-cuivre', 'spirit_queen', true],
        "Clé d'or" => ['cle-dor', 'wizards_of_morcar', true],
        "Clé d'argent" => ['cle-dargent', 'wizards_of_morcar', true],
        'Clé en os' => ['cle-en-os', 'crypte_tenebres', true],
        'Clé de la voûte' => ['cle-de-la-voute', 'jungles_delthrak', true],
        'Trousseau de clés' => ['trousseau-de-cles', 'dread_moon', true],
        'Amulette étoilée' => ['amulette-etoilee', 'dread_moon', false],
        'Charme lunaire' => ['charme-lunaire', 'dread_moon', false],
        'Carte de Glordrin' => ['carte-de-glordrin', 'first_light', false],
    ];
}

/** Les identifiants en base des onze objets du lot. */
function e3Ids(): array
{
    return Objet::whereIn('nom', array_keys(e3Objets()))->pluck('id')->map(fn ($id) => (int) $id)->all();
}

// ---------------------------------------------------------------- Le catalogue

it('publie chaque objet du lot au catalogue du constructeur, sous le slug de son nom', function (string $nom, string $slug, string $boite, bool $questuel) {
    expect(CatalogueConstructeur::slug($nom))->toBe($slug);

    $publies = collect(app(CatalogueConstructeur::class)->payload()['objets'])->pluck('slug')->all();
    expect($publies)->toContain($slug);
    expect(Objet::where('nom', $nom)->count())->toBe(1);
})->with(array_map(fn (string $nom, array $v) => [$nom, $v[0], $v[1], $v[2]], array_keys(e3Objets()), e3Objets()));

it('a la forme de la Clé de laiton : tresor, unique, sans prix imprimé, hors marché, et quitte le sac seulement si elle est de quête', function (string $nom, string $slug, string $boite, bool $questuel) {
    $objet = Objet::where('nom', $nom)->firstOrFail();

    expect($objet->categorie)->toBe('tresor')
        ->and($objet->rarete)->toBe('unique')
        ->and((int) $objet->prix_base)->toBe(0)
        ->and($objet->boite)->toBe($boite)
        ->and($objet->effet['hors_marche'] ?? false)->toBeTrue()
        ->and(array_key_exists('objet_de_quete', (array) $objet->effet))->toBe($questuel);
})->with(array_map(fn (string $nom, array $v) => [$nom, $v[0], $v[1], $v[2]], array_keys(e3Objets()), e3Objets()));

it('ne se vend jamais et ne s\'achète pas à l\'étal', function (string $nom) {
    $objet = Objet::where('nom', $nom)->firstOrFail();

    expect(PhaseMarche::estHorsMarche($objet))->toBeTrue()
        ->and(PhaseMarche::motifRefusVente($objet))->toBeString();
})->with(array_keys(e3Objets()));

it('l\'étal du marché d\'une campagne ne propose aucun de ces objets, et l\'étal n\'est pas vide pour autant', function () {
    $partie = e3Partie($this, e3Campagne());

    $etal = collect(app(PhaseMarche::class)->etal($partie['groupe']));

    expect($etal)->not->toBeEmpty()
        ->and($etal->pluck('objet_id')->map(fn ($id) => (int) $id)->intersect(e3Ids())->values()->all())->toBe([]);
});

it('le tirage du coffre d\'artefact d\'une campagne RPG ne les sort jamais, même si toutes les boîtes du thème sont admises', function () {
    $partie = e3Partie($this, e3Campagne());
    // Toutes les boîtes admises : seule la nature de l'objet peut l'écarter — c'est ce que la preuve doit établir.
    $partie['groupe']->update(['boites_bestiaire' => DemarreurQuete::BOITES_THEMATIQUES, 'origine_boites' => 'manuel']);

    $choisir = new ReflectionMethod(DeckFouille::class, 'choisirArtefact');
    $tires = [];
    for ($graine = 1; $graine <= 80; $graine++) {
        $tires[] = $choisir->invoke(app(DeckFouille::class), $partie['groupe']->fresh(), new PrngLineaire($graine));
    }
    $tires = array_values(array_filter($tires, fn ($id) => $id !== null));

    expect($tires)->not->toBeEmpty()
        ->and(array_values(array_intersect($tires, e3Ids())))->toBe([]);
});

// ---------------------------------------------------------------- Les portes à clé, en jeu

it('une porte à clé ne s\'ouvre qu\'avec l\'objet qu\'elle désigne, par les routes de la manette', function (string $nom, string $slug) {
    $campagne = e3Campagne(['type' => 'cle', 'objet' => $slug]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $heros] = e3Partie($this, $campagne);
    expect(e3Options($this, $groupe, $heros)->where('type', 'ouvrir_porte')->all())->toBe([]);

    RangementObjet::ranger(Objet::where('nom', $nom)->firstOrFail(), (int) $heros->id, 1);
    $option = e3Options($this, $groupe, $heros)->firstWhere('type', 'ouvrir_porte');
    expect($option['libelle'] ?? null)->toEndWith('(clé)');

    $this->postJson("/api/groupes/{$groupe->identifiant}/choix", ['option_id' => $option['id']])->assertAccepted()
        ->assertJsonPath('resultat.cause', 'cle');
    expect(data_get($quete->carte->fresh()->grille, 'portes.0.etat'))->toBe(MoteurPortes::ETAT_OUVERTE);
})->with([
    'Clé de cristal' => ['Clé de cristal', 'cle-de-cristal'],
    "Clé d'onyx" => ["Clé d'onyx", 'cle-donyx'],
    'Clé de cuivre' => ['Clé de cuivre', 'cle-de-cuivre'],
    "Clé d'or" => ["Clé d'or", 'cle-dor'],
    "Clé d'argent" => ["Clé d'argent", 'cle-dargent'],
    'Clé en os' => ['Clé en os', 'cle-en-os'],
    'Clé de la voûte' => ['Clé de la voûte', 'cle-de-la-voute'],
    'Trousseau de clés' => ['Trousseau de clés', 'trousseau-de-cles'],
    'Amulette étoilée' => ['Amulette étoilée', 'amulette-etoilee'],
]);

it('la Clé de la voûte ouvre la porte à l\'adjacence, sans action : la note `entree` garde `si_porte`', function () {
    $campagne = e3Campagne(['type' => 'note'], [
        ['repere' => 'V', 'quand' => ['declencheur' => MotsClesQuete::ENTREE, 'cible' => ['case' => ['x' => 6, 'y' => 3]], 'si_porte' => 'cle-de-la-voute'],
            'alors' => [['effet' => MotsClesQuete::OUVRIR_PORTE, 'porte' => 0]]],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $heros] = e3Partie($this, $campagne);
    $case = ['case' => ['x' => 6, 'y' => 3]];
    expect(data_get($quete->carte->fresh()->grille, 'portes.0.etat'))->toBe(MoteurPortes::ETAT_VERROUILLEE);

    // Sans la clé : la note ne joue pas, la porte reste close.
    expect(app(NotesDeQuete::class)->signaler($quete->fresh(), MotsClesQuete::ENTREE, $case, $heros->fresh()))->toBe([])
        ->and(data_get($quete->carte->fresh()->grille, 'portes.0.etat'))->toBe(MoteurPortes::ETAT_VERROUILLEE);

    // Avec la clé, le héros qui arrive à côté de la porte l'ouvre, sans rien consommer.
    RangementObjet::ranger(Objet::where('nom', 'Clé de la voûte')->firstOrFail(), (int) $heros->id, 1);
    $jouees = app(NotesDeQuete::class)->signaler($quete->fresh(), MotsClesQuete::ENTREE, $case, $heros->fresh());

    expect($jouees)->toHaveCount(1)
        ->and(data_get($quete->carte->fresh()->grille, 'portes.0.etat'))->toBe(MoteurPortes::ETAT_OUVERTE)
        ->and($heros->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('nom', 'Clé de la voûte'))->exists())->toBeTrue();
});

it('le Trousseau de clés ne sert qu\'une fois : la note `ouverture_porte` le détruit chez celui qui a ouvert', function () {
    $campagne = e3Campagne(['type' => 'cle', 'objet' => 'trousseau-de-cles'], [
        ['repere' => 'T', 'quand' => ['declencheur' => MotsClesQuete::OUVERTURE_PORTE, 'cible' => ['porte' => 0]],
            'alors' => [['effet' => MotsClesQuete::DETRUIRE_OBJET, 'slug' => 'trousseau-de-cles']]],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $heros] = e3Partie($this, $campagne);
    RangementObjet::ranger(Objet::where('nom', 'Trousseau de clés')->firstOrFail(), (int) $heros->id, 1);
    $option = e3Options($this, $groupe, $heros)->firstWhere('type', 'ouvrir_porte');

    $this->postJson("/api/groupes/{$groupe->identifiant}/choix", ['option_id' => $option['id']])->assertAccepted();

    expect(data_get($quete->carte->fresh()->grille, 'portes.0.etat'))->toBe(MoteurPortes::ETAT_OUVERTE)
        ->and($heros->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('nom', 'Trousseau de clés'))->exists())->toBeFalse();
});

// ---------------------------------------------------------------- Le porteur du Charme

it('ne déclenche la note `si_porte` que pour le héros qui porte l\'objet désigné', function (string $nom, string $slug) {
    $campagne = e3Campagne(null, [
        ['repere' => 'C', 'quand' => ['declencheur' => MotsClesQuete::ENTREE, 'cible' => ['case' => ['x' => 5, 'y' => 3]], 'si_porte' => $slug],
            'alors' => [['effet' => MotsClesQuete::TEXTE, 'texte' => 'Le Charme répond.']]],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    ['quete' => $quete, 'heros' => $heros] = e3Partie($this, $campagne);
    $notes = app(NotesDeQuete::class);
    $case = ['case' => ['x' => 5, 'y' => 3]];

    expect($notes->attend($quete->fresh(), MotsClesQuete::ENTREE, $case, $heros->fresh()))->toBeFalse();

    RangementObjet::ranger(Objet::where('nom', $nom)->firstOrFail(), (int) $heros->id, 1);
    expect($notes->attend($quete->fresh(), MotsClesQuete::ENTREE, $case, $heros->fresh()))->toBeTrue();
    expect($notes->signaler($quete->fresh(), MotsClesQuete::ENTREE, $case, $heros->fresh()))->toHaveCount(1);
})->with([
    'Charme lunaire' => ['Charme lunaire', 'charme-lunaire'],
    'Carte de Glordrin' => ['Carte de Glordrin', 'carte-de-glordrin'],
]);

// ---------------------------------------------------------------- La fin de quête

it('un objet de quête quitte le sac à la fin de la quête ; l\'Amulette et le Charme, qui traversent les quêtes, restent', function (string $nom, bool $questuel) {
    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $heros] = e3Partie($this, e3Campagne());
    RangementObjet::ranger(Objet::where('nom', $nom)->firstOrFail(), (int) $heros->id, 1);

    app(ResolveurTour::class)->terminerQuete($groupe->fresh(), $quete->fresh());

    expect($heros->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('nom', $nom))->exists())->toBe(! $questuel);
})->with(array_map(fn (string $nom, array $v) => [$nom, $v[2]], array_keys(e3Objets()), e3Objets()));
