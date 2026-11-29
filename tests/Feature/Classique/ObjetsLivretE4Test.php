<?php

declare(strict_types=1);

use App\Engine\Des\LanceurDeterministe;
use App\Engine\Des\LanceurDes;
use App\Engine\DureeEffet;
use App\Engine\MotsClesQuete;
use App\Engine\TypeDegat;
use App\Models\Groupe;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Aleatoire\PrngLineaire;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CatalogueConstructeur;
use App\Partie\Classique\NotesDeQuete;
use App\Partie\Classique\PorteurObjet;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\DemarreurQuete;
use App\Partie\Equipement;
use App\Partie\Fouille\DeckFouille;
use App\Partie\Marche\PhaseMarche;
use App\Partie\MoteurSorts;
use App\Partie\RangementObjet;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LES OBJETS DES LIVRETS, LOT E4 (2026-11-28) — la mécanique neuve et le geste qui exige un objet porté. Huit objets ajoutés à
 * `ObjetSeeder` ; trois mécaniques : la durée « fin de la quête » (l'huile d'immunité à l'acide), le porteur de DEUX objets
 * (`si_porte: [a, b]`, les deux moitiés de la clé d'onyx), le contact d'une FIGURE (`pres_de_la_figure`, l'anneau de Ragnar).
 *
 * Sources (pages imprimées, hors dépôt) : Mage of the Mirror F7539 p. 8 (la cotte) ; Prophecy of Telor G0052 p. 6 (le tome) ;
 * Crypt of Perpetual Darkness G1798 p. 13 (l'huile) ; Spirit Queen's Torment G0053 p. 17 (les deux moitiés) ; Jungles of
 * Delthrak F9907 p. 39 (le lys) ; Wizards of Morcar G1504 p. 19 (l'anneau), p. 33 (le cœur de Brak-Fellorn).
 *
 * Plateau et quête : ceux de `DocumentExemple`, INVENTÉS. Chaque test passe par les vraies routes (menu, choix) quand le geste
 * ou l'objet s'y joue, et par le résolveur (`ResolveurTour::frapper()`) quand il s'agit d'un coup ; les notes se signalent par
 * la couture réelle (`NotesDeQuete::signaler()`), comme les autres lots.
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, ObjetSeeder::class, ConditionSeeder::class, MobilierSeeder::class, MonstreSeeder::class,
        PiegeSeeder::class, TerrainSeeder::class, SortSeeder::class, SortDreadSeeder::class]);
});

/** Les huit objets du lot : nom, slug (dérivé de `Str::slug()`), boîte, et s'il quitte le sac à la fin de la quête. */
function e4oObjets(): array
{
    return [
        'Cotte de mailles elfique' => ['cotte-de-mailles-elfique', 'mage_du_miroir', false],
        'Tome du sorcier' => ['tome-du-sorcier', 'prophecy_telor', true],
        "Huile d'immunité à l'acide" => ['huile-dimmunite-a-lacide', 'crypte_tenebres', true],
        "Moitié de clé d'onyx (1)" => ['moitie-de-cle-donyx-1', 'spirit_queen', true],
        "Moitié de clé d'onyx (2)" => ['moitie-de-cle-donyx-2', 'spirit_queen', true],
        'Lys netherbloom' => ['lys-netherbloom', 'jungles_delthrak', true],
        'Anneau du serment' => ['anneau-du-serment', 'wizards_of_morcar', true],
        'Cœur de Brak-Fellorn' => ['coeur-de-brak-fellorn', 'wizards_of_morcar', true],
    ];
}

/** Les identifiants en base des objets du lot. */
function e4oIds(): array
{
    return Objet::whereIn('nom', array_keys(e4oObjets()))->pluck('id')->map(fn ($id) => (int) $id)->all();
}

function e4oObjet(string $slug): Objet
{
    return app(CatalogueConstructeur::class)->index('objets')[$slug] ?? throw new RuntimeException("Objet absent : {$slug}");
}

/** La campagne d'exemple, sans prérequis de classe, dont la quête 1 reçoit ces champs. */
function e4oCampagne(array $quete = []): array
{
    $campagne = DocumentExemple::campagne();
    $campagne['prerequis_heros'] = [];
    $campagne['quetes'][0] = array_replace($campagne['quetes'][0], $quete);

    return $campagne;
}

/**
 * Une partie jouée sur cette campagne, un héros de la classe donnée, posé en (`$x`, `$y`) : `['code', 'groupe', 'quete', 'heros']`.
 *
 * @return array{code: string, groupe: Groupe, quete: Quete, heros: Personnage}
 */
function e4oPartie(object $test, array $campagne, string $classe = 'barbare', int $x = 4, int $y = 3): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne);
    $alice = connecterJoueur('alice');
    $heros = Personnage::create([
        'joueur_id' => $alice->id, 'nom' => 'Albrecht', 'classe' => $classe, 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 4, 'pv_mind' => 4,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $heros->id])
        ->assertCreated()->json('groupe.identifiant');
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();
    $quete = Quete::findOrFail($groupe->refresh()->quete_courante_id);
    $quete->etatsPersonnages()->update(['position_x' => $x, 'position_y' => $y]);

    return ['code' => $code, 'groupe' => $groupe, 'quete' => $quete, 'heros' => $heros];
}

/** Les options du menu du héros, relues sans le cache. */
function e4oOptions(object $test, Groupe $groupe, Personnage $heros): \Illuminate\Support\Collection
{
    Cache::forget(\App\Jobs\GenererMenu::cleDuHeros($groupe, $heros));

    return collect($test->getJson("/api/groupes/{$groupe->identifiant}/menu")->assertOk()->json('menu.options'));
}

/**
 * Le héros se place en (`$x`, `$y`) et frappe la figure posée de rang `$rang`, avec ces dés. Convention du moteur (E2) : un
 * CRÂNE vaut 1 (touche), un bouclier blanc 4, le reste 6 ne fait rien — d'où le remplissage à 6 après les dés d'attaque.
 */
function e4oFrapper(array $partie, int $rang, int $x, int $y, array $des): array
{
    app()->instance(LanceurDes::class, new LanceurDeterministe([...$des, ...array_fill(0, 40, 6)]));
    $quete = $partie['quete']->fresh();
    $instance = NotesDeQuete::figuresPosees($quete)->get($rang)->fresh();
    $etat = $quete->etatsPersonnages()->where('personnage_id', $partie['heros']->id)->firstOrFail();
    $etat->update(['position_x' => $x, 'position_y' => $y]);

    return app(ResolveurTour::class)->frapper($partie['groupe']->fresh(), $quete, $etat->fresh(), $partie['heros']->fresh(), $instance);
}

/** Donne un objet du catalogue au héros, et rend sa ligne d'inventaire. */
function e4oDonner(Personnage $heros, string $slug): void
{
    RangementObjet::ranger(e4oObjet($slug), (int) $heros->id, 1);
}

function e4oPorte(Personnage $heros, string $slug): bool
{
    return $heros->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('id', e4oObjet($slug)->id))->exists();
}

/** Le début du tour suivant : le héros a de nouveau son action (`a_agi` remis à faux, comme le fait la fin de tour). */
function e4oNouveauTour(array $partie): void
{
    $partie['quete']->etatsPersonnages()->update(['a_agi' => false]);
}

/**
 * Le héros boit (ou lit) l'objet de cette ligne d'inventaire, sur lui-même, par la route réelle : le menu est lu d'abord, puis le
 * choix porte la clé de l'entrée et la cible légale (`heros_adjacent`, le héros lui-même).
 */
function e4oBoire(object $test, array $partie, Personnage $heros, $ligne): \Illuminate\Testing\TestResponse
{
    e4oOptions($test, $partie['groupe'], $heros);

    return $test->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => 'utiliser_objet',
        'parametres' => ['cle' => "objet:{$ligne->id}", 'cible_id' => (int) $heros->id]]);
}

/** Le menu offre-t-il le geste de rang `$rang` ? */
function e4oGesteOffert(object $test, Groupe $groupe, Personnage $heros, int $rang): bool
{
    return e4oOptions($test, $groupe, $heros)->contains(fn ($o) => ($o['id'] ?? null) === "geste_{$rang}");
}

// ---------------------------------------------------------------- Le catalogue : huit objets, sans prix, hors marché

it('publie les huit objets du lot sous le slug de leur nom, sans prix imprimé, hors marché, rareté unique', function (string $nom, string $slug, string $boite, bool $questuel) {
    $objet = e4oObjet($slug);

    expect($objet->nom)->toBe($nom)
        ->and((int) $objet->prix_base)->toBe(0)
        ->and($objet->rarete)->toBe('unique')
        ->and($objet->boite)->toBe($boite)
        ->and($objet->effet['hors_marche'] ?? false)->toBeTrue()
        ->and((bool) ($objet->effet['objet_de_quete'] ?? false))->toBe($questuel)
        ->and(PhaseMarche::estHorsMarche($objet))->toBeTrue();
})->with(array_map(fn (string $nom, array $v) => [$nom, $v[0], $v[1], $v[2]], array_keys(e4oObjets()), array_values(e4oObjets())));

// ---------------------------------------------------------------- 1. La cotte de mailles elfique

it('la cotte de mailles elfique ne va qu\'à l\'Elfe : un barbare ne la porte pas ; l\'Elfe la porte et gagne deux dés de défense', function () {
    $partie = e4oPartie($this, e4oCampagne(), 'elfe');
    $elfe = $partie['heros']->fresh();
    $barbare = Personnage::create([
        'joueur_id' => $elfe->joueur_id, 'nom' => 'Brutus', 'classe' => 'barbare', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 4, 'pv_mind' => 4,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    $cotte = e4oObjet('cotte-de-mailles-elfique');

    expect(app(Equipement::class)->estAccessible($elfe, $cotte))->toBeTrue()
        ->and(app(Equipement::class)->estAccessible($barbare, $cotte))->toBeFalse();

    e4oDonner($elfe, 'cotte-de-mailles-elfique');
    $avant = (int) $elfe->fresh()->des_defense;
    $ligne = $elfe->fresh()->inventaire()->where('objet_id', $cotte->id)->firstOrFail();
    app(Equipement::class)->equiper($elfe->fresh(), $ligne);

    expect((int) $elfe->fresh()->des_defense)->toBe($avant + 2);
});

it('la récompense de la quête 1 (Mage of the Mirror) remet la cotte à l\'Elfe, la quête gagnée', function () {
    $campagne = e4oCampagne([
        'recompense' => ['or' => 0, 'partage' => 'groupe', 'objets' => [['slug' => 'cotte-de-mailles-elfique']]],
        'monstres' => [['slug' => 'gobelin', 'x' => 5, 'y' => 2]],
        'fin' => ['type' => 'vaincre', 'cibles' => [0], 'libelle' => 'Vaincre le gobelin.'],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    $partie = e4oPartie($this, $campagne, 'elfe', 4, 2);
    e4oFrapper($partie, 0, 4, 2, [1, 1, 1]);

    // Objectif accompli, l'Elfe sort par l'escalier : c'est la sortie qui clôt la quête, et la récompense se verse.
    expect($partie['quete']->fresh()->objectifAccompli())->toBeTrue();
    $partie['quete']->etatsPersonnages()->update(['position_x' => 2, 'position_y' => 4]);
    e4oOptions($this, $partie['groupe'], $partie['heros']);
    $this->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => 'sortir_donjon'])->assertAccepted();

    expect($partie['quete']->fresh()->etat)->toBe('terminee')
        ->and(e4oPorte($partie['heros'], 'cotte-de-mailles-elfique'))->toBeTrue();
});

// ---------------------------------------------------------------- 2. Le tome du sorcier : un lanceur, une fois

it('le tome du sorcier : un lanceur le lit une fois, et regagne tous ses sorts épuisés', function () {
    $partie = e4oPartie($this, e4oCampagne(), 'magicien');
    $mage = $partie['heros']->fresh();
    // Le magicien part avec le feu, l'eau et la terre (`MoteurSorts::NB_ELEMENTS_DEPART`) : on lui donne le feu.
    app(MoteurSorts::class)->attacherElement($mage, 'feu');
    DB::table('personnage_sorts')->where('personnage_id', $mage->id)->update(['disponible' => false]);
    expect(DB::table('personnage_sorts')->where('personnage_id', $mage->id)->where('disponible', false)->count())->toBeGreaterThan(0);

    e4oDonner($mage, 'tome-du-sorcier');
    $ligne = $mage->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('id', e4oObjet('tome-du-sorcier')->id))->firstOrFail();
    expect(e4oOptions($this, $partie['groupe'], $mage)->pluck('id')->all())->toContain('utiliser_objet');

    e4oBoire($this, $partie, $mage, $ligne)->assertAccepted();

    expect(DB::table('personnage_sorts')->where('personnage_id', $mage->id)->where('disponible', false)->count())->toBe(0)
        ->and(e4oPorte($mage, 'tome-du-sorcier'))->toBeFalse();
});

it('le tome du sorcier ne se lit pas hors des lanceurs : un barbare qui le tient ne peut pas le boire, et le tome reste dans son sac', function () {
    $partie = e4oPartie($this, e4oCampagne(), 'barbare');
    $barbare = $partie['heros']->fresh();
    e4oDonner($barbare, 'tome-du-sorcier');
    $ligne = $barbare->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('id', e4oObjet('tome-du-sorcier')->id))->firstOrFail();

    // Le menu ne lui offre pas le tome : il ne montre que ce que le résolveur acceptera (la règle dure du projet).
    $entree = collect(data_get(e4oOptions($this, $partie['groupe'], $barbare)->firstWhere('id', 'utiliser_objet'), 'parametres.objets', []))
        ->firstWhere('cle', "objet:{$ligne->id}");
    expect($entree === null || ($entree['disponible'] ?? true) === false)->toBeTrue();

    // Et si le choix est forcé, le résolveur le refuse, et le tome reste dans le sac.
    e4oBoire($this, $partie, $barbare, $ligne)->assertStatus(422);
    expect(e4oPorte($barbare, 'tome-du-sorcier'))->toBeTrue();
});

// ---------------------------------------------------------------- 3. L'huile d'immunité à l'acide : toute la quête

it('l\'huile d\'immunité à l\'acide : un héros la boit, l\'acide ne l\'atteint plus pour toute la quête, le feu non ; la quête finie, elle tombe', function () {
    $partie = e4oPartie($this, e4oCampagne());
    $heros = $partie['heros']->fresh();
    e4oDonner($heros, 'huile-dimmunite-a-lacide');
    $ligne = $heros->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('id', e4oObjet('huile-dimmunite-a-lacide')->id))->firstOrFail();

    e4oBoire($this, $partie, $heros, $ligne)->assertAccepted();

    $moteur = app(MoteurSorts::class);
    $protege = fn () => $heros->fresh()->conditions()->where('nom', "Insensible à l'acide")->exists();
    expect($protege())->toBeTrue();

    // Trois coups d'acide : la protection ne se rompt pas au premier, comme la Potion de résistance au feu.
    expect([$moteur->absorbeDegat($heros->fresh(), TypeDegat::ACIDE), $moteur->absorbeDegat($heros->fresh(), TypeDegat::ACIDE),
        $moteur->absorbeDegat($heros->fresh(), TypeDegat::ACIDE)])->toBe([true, true, true])
        ->and($protege())->toBeTrue()
        ->and($moteur->absorbeDegat($heros->fresh(), TypeDegat::FEU))->toBeFalse();

    // Le dénouement de la quête la dissipe, et seulement elle.
    $moteur->expirerBuffsQuete($partie['quete']->fresh(), DureeEffet::FIN_DE_QUETE);
    expect($protege())->toBeFalse();
});

// ---------------------------------------------------------------- 4. Les deux moitiés de la clé d'onyx

it('les deux moitiés de la clé d\'onyx : une gargouille vaincue donne une moitié ; réunies dans le sac d\'un héros, elles deviennent la clé à la porte', function () {
    $campagne = e4oCampagne([
        // Dans la galerie : la porte 0 (le bord (6, 3)-(7, 3)) coupe le contact, comme pour tout mur de carte construite.
        'monstres' => [['slug' => 'gobelin', 'x' => 8, 'y' => 3], ['slug' => 'gobelin', 'x' => 8, 'y' => 4]],
        'notes' => [
            ['repere' => 'A', 'quand' => ['declencheur' => MotsClesQuete::MORT, 'cible' => ['monstre' => 0]],
                'alors' => [['effet' => MotsClesQuete::OBJET, 'slug' => 'moitie-de-cle-donyx-1']]],
            ['repere' => 'C', 'quand' => ['declencheur' => MotsClesQuete::MORT, 'cible' => ['monstre' => 1]],
                'alors' => [['effet' => MotsClesQuete::OBJET, 'slug' => 'moitie-de-cle-donyx-2']]],
            ['repere' => 'D', 'quand' => ['declencheur' => MotsClesQuete::ENTREE, 'cible' => ['case' => ['x' => 6, 'y' => 3]],
                'si_porte' => ['moitie-de-cle-donyx-1', 'moitie-de-cle-donyx-2']],
                'alors' => [['effet' => MotsClesQuete::REMPLACER_OBJET, 'slug' => 'moitie-de-cle-donyx-1', 'par' => 'cle-donyx', 'du_heros' => true],
                    ['effet' => MotsClesQuete::DETRUIRE_OBJET, 'slug' => 'moitie-de-cle-donyx-2']]],
        ],
        'fin' => ['type' => 'vaincre', 'cibles' => [0, 1], 'libelle' => 'Vaincre les deux gargouilles.'],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    $partie = e4oPartie($this, $campagne);
    $heros = $partie['heros'];

    e4oFrapper($partie, 0, 7, 3, [1, 1, 1]);
    expect(e4oPorte($heros, 'moitie-de-cle-donyx-1'))->toBeTrue();

    // Une seule moitié ne fait pas la clé : la case de la porte ne joue rien.
    expect(app(NotesDeQuete::class)->signaler($partie['quete']->fresh(), MotsClesQuete::ENTREE, ['case' => ['x' => 6, 'y' => 3]], $heros->fresh()))->toBe([])
        ->and(e4oPorte($heros, 'cle-donyx'))->toBeFalse();

    e4oFrapper($partie, 1, 7, 4, [1, 1, 1]);
    expect(e4oPorte($heros, 'moitie-de-cle-donyx-2'))->toBeTrue();

    // Les deux moitiés dans le même sac : la case de la porte les réunit.
    $jouees = app(NotesDeQuete::class)->signaler($partie['quete']->fresh(), MotsClesQuete::ENTREE, ['case' => ['x' => 6, 'y' => 3]], $heros->fresh());
    expect($jouees)->toHaveCount(1)
        ->and(e4oPorte($heros, 'cle-donyx'))->toBeTrue()
        ->and(e4oPorte($heros, 'moitie-de-cle-donyx-1'))->toBeFalse()
        ->and(e4oPorte($heros, 'moitie-de-cle-donyx-2'))->toBeFalse();
});

it('une liste `si_porte` veut TOUS ses objets : un héros qui n\'en porte qu\'un ne la satisfait pas', function () {
    $heros = e4oPartie($this, e4oCampagne())['heros']->fresh();
    e4oDonner($heros, 'moitie-de-cle-donyx-1');

    expect(PorteurObjet::porte($heros, ['moitie-de-cle-donyx-1', 'moitie-de-cle-donyx-2']))->toBeFalse()
        ->and(PorteurObjet::porte($heros, ['moitie-de-cle-donyx-1']))->toBeTrue()
        ->and(PorteurObjet::porte($heros, []))->toBeFalse();

    e4oDonner($heros, 'moitie-de-cle-donyx-2');
    expect(PorteurObjet::porte($heros->fresh(), ['moitie-de-cle-donyx-1', 'moitie-de-cle-donyx-2']))->toBeTrue();
});

// ---------------------------------------------------------------- 5. Les gestes qui exigent un objet porté

it('le geste de l\'anneau : montré à Ragnar depuis une case voisine, il se retire au tour du MJ ; sans l\'anneau, ou loin de lui, rien ne se propose', function () {
    $campagne = e4oCampagne([
        'monstres' => [['slug' => 'gobelin', 'x' => 5, 'y' => 3, 'nom' => 'Sir Ragnar', 'increvable' => true],
            ['slug' => 'gobelin', 'x' => 8, 'y' => 4, 'nom' => 'Mercenaire']],
        'gestes' => [['libelle' => 'Montrer l\'anneau du serment à Ragnar', 'salle' => 'entree', 'pres_de_la_figure' => 0,
            'si_porte' => 'anneau-du-serment', 'alors' => [['effet' => MotsClesQuete::DRAPEAU, 'nom' => 'ragnar_retraite']]]],
        'notes' => [['repere' => 'R', 'quand' => ['declencheur' => MotsClesQuete::TOUR_DU_MJ, 'cible' => ['tour' => 1], 'si_drapeau' => 'ragnar_retraite'],
            'alors' => [['effet' => MotsClesQuete::RETIRER, 'monstres' => [0, 1]]]]],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    $partie = e4oPartie($this, $campagne, 'barbare', 4, 3);
    $heros = $partie['heros']->fresh();
    $groupe = $partie['groupe'];

    // Sans l'anneau, à côté de Ragnar : rien.
    expect(e4oGesteOffert($this, $groupe, $heros, 0))->toBeFalse();

    // Avec l'anneau, loin de lui : rien.
    e4oDonner($heros, 'anneau-du-serment');
    $partie['quete']->etatsPersonnages()->update(['position_x' => 2, 'position_y' => 2]);
    expect(e4oGesteOffert($this, $groupe, $heros, 0))->toBeFalse();

    // Avec l'anneau, à côté de Ragnar (4, 3 touche 5, 3) : le geste se propose, et le héros le fait.
    $partie['quete']->etatsPersonnages()->update(['position_x' => 4, 'position_y' => 3]);
    expect(e4oGesteOffert($this, $groupe, $heros, 0))->toBeTrue();
    $this->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => 'geste_0'])->assertAccepted();
    expect($partie['quete']->fresh()->aDrapeau('ragnar_retraite'))->toBeTrue()
        ->and(e4oPorte($heros, 'anneau-du-serment'))->toBeTrue(); // l'anneau ne se consomme pas

    // Le tour du MJ commence : Ragnar et le mercenaire quittent le plateau, sans être tués.
    $quete = $partie['quete']->fresh();
    $joueesMJ = app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::TOUR_DU_MJ, ['tour' => 1]);
    expect($joueesMJ)->toHaveCount(1);
    $ragnar = NotesDeQuete::figuresPosees($quete->fresh())->get(0)->fresh();
    expect($ragnar->etat)->toBe('vaincu')
        ->and(data_get($ragnar->habillage, 'retire'))->toBeTrue();
});

it('le cœur de Brak-Fellorn : un porteur au contact du coffre le détruit ; avant, la figure reste debout à 1 PV ; après, elle tombe', function () {
    $campagne = e4oCampagne([
        // Deux points de Corps : le premier coup, à trois crânes, passerait à zéro — le plancher le laisse à 1.
        'monstres' => [['slug' => 'gobelin', 'x' => 5, 'y' => 3, 'nom' => 'Brak-Fellorn', 'pv_body' => 2, 'increvable' => ['sauf_drapeau' => 'coeur_detruit']]],
        // La table du plateau d'exemple (4, 4) joue le coffre : le geste se fait au contact du meuble d'index 0.
        'gestes' => [['libelle' => 'Détruire le cœur de Brak-Fellorn', 'salle' => 'entree', 'pres_du_meuble' => 0,
            'si_porte' => 'coeur-de-brak-fellorn', 'alors' => [['effet' => MotsClesQuete::DETRUIRE_OBJET, 'slug' => 'coeur-de-brak-fellorn'],
                ['effet' => MotsClesQuete::DRAPEAU, 'nom' => 'coeur_detruit']]]],
        'fin' => ['type' => 'vaincre', 'cibles' => [0], 'libelle' => 'Abattre Brak-Fellorn.'],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    $partie = e4oPartie($this, $campagne, 'barbare', 5, 4);
    $heros = $partie['heros']->fresh();
    e4oDonner($heros, 'coeur-de-brak-fellorn');

    // Un coup mortel avant le cœur détruit : la figure tient debout à 1 PV (le plancher « increvable »).
    e4oFrapper($partie, 0, 5, 4, [1, 1, 1]);
    $brak = NotesDeQuete::figuresPosees($partie['quete']->fresh())->get(0)->fresh();
    expect($brak->etat)->toBe('actif')
        ->and((int) $brak->pv_body)->toBe(1);

    // Le porteur, au contact du coffre (la table, (4, 4) touche (5, 4)), détruit le cœur par son action (un tour suivant).
    e4oNouveauTour($partie);
    expect(e4oGesteOffert($this, $partie['groupe'], $heros, 0))->toBeTrue();
    $this->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => 'geste_0'])->assertAccepted();
    expect(e4oPorte($heros, 'coeur-de-brak-fellorn'))->toBeFalse()
        ->and($partie['quete']->fresh()->aDrapeau('coeur_detruit'))->toBeTrue();

    // Le cœur détruit, le même coup l'achève.
    e4oNouveauTour($partie);
    e4oFrapper($partie, 0, 5, 4, [1, 1, 1]);
    expect(NotesDeQuete::figuresPosees($partie['quete']->fresh())->get(0)->fresh()->etat)->not->toBe('actif');
});

it('le lys netherbloom : une fois le Scion vaincu, le héros qui le porte touche le cœur-graine, et la quête finit', function () {
    $campagne = e4oCampagne([
        'monstres' => [['slug' => 'gobelin', 'x' => 5, 'y' => 3, 'nom' => 'Bloomrot Scion']],
        'notes' => [['repere' => 'S', 'quand' => ['declencheur' => MotsClesQuete::MORT, 'cible' => ['monstre' => 0]],
            'alors' => [['effet' => MotsClesQuete::DRAPEAU, 'nom' => 'scion_abattu']]]],
        'gestes' => [['libelle' => 'Toucher le cœur-graine avec le lys', 'salle' => 'entree', 'si_drapeau' => 'scion_abattu',
            'si_porte' => 'lys-netherbloom', 'alors' => [['effet' => MotsClesQuete::DRAPEAU, 'nom' => 'coeur_graine_detruit']]]],
        'fin' => ['type' => 'drapeau', 'drapeau' => 'coeur_graine_detruit', 'libelle' => 'Détruire le cœur-graine.'],
    ]);
    expect(app(ValidationCampagne::class)->valider($campagne))->toBe([]);

    $partie = e4oPartie($this, $campagne, 'barbare', 4, 3);
    $heros = $partie['heros']->fresh();
    e4oDonner($heros, 'lys-netherbloom');

    // Le Scion debout : le geste ne se propose pas, même au porteur du lys.
    expect(e4oGesteOffert($this, $partie['groupe'], $heros, 0))->toBeFalse();

    e4oFrapper($partie, 0, 4, 3, [1, 1, 1]);
    e4oNouveauTour($partie);
    expect($partie['quete']->fresh()->aDrapeau('scion_abattu'))->toBeTrue()
        ->and(e4oGesteOffert($this, $partie['groupe'], $heros, 0))->toBeTrue();

    $this->postJson("/api/groupes/{$partie['code']}/choix", ['option_id' => 'geste_0'])->assertAccepted();

    // Fin « drapeau » (comme toute fin drapeau du mode classique, `NotesDeQueteTest`) : l'objectif est accompli, et c'est la
    // sortie du donjon qui clôt la quête. La conclusion du livret se lit à ce moment-là.
    expect($partie['quete']->fresh()->aDrapeau('coeur_graine_detruit'))->toBeTrue()
        ->and($partie['quete']->fresh()->objectifAccompli())->toBeTrue();
});

// ---------------------------------------------------------------- Les refus nommés

it('refuse une liste `si_porte` vide, un slug inconnu dans la liste, et une figure hors rang pour `pres_de_la_figure`', function () {
    $avec = fn (array $geste) => e4oCampagne(['gestes' => [array_replace([
        'libelle' => 'Un geste', 'salle' => 'entree', 'alors' => [['effet' => MotsClesQuete::DRAPEAU, 'nom' => 'x']],
    ], $geste)]]);
    $codes = fn (array $campagne) => array_column(app(ValidationCampagne::class)->valider($campagne), 'code');

    expect($codes($avec(['si_porte' => []])))->toContain(ValidationCampagne::VALEUR_INVALIDE)
        ->and($codes($avec(['si_porte' => ['cle-inconnue']])))->toContain(ValidationCampagne::CATALOGUE_INCONNU)
        ->and($codes($avec(['si_porte' => ['moitie-de-cle-donyx-1', 'moitie-de-cle-donyx-2']])))->toBe([])
        // La quête d'exemple pose UNE figure (rang 0) : le rang 5 ne désigne rien.
        ->and($codes($avec(['pres_de_la_figure' => 5])))->toContain(ValidationCampagne::CIBLE_INCONNUE);
});

// ---------------------------------------------------------------- Isolement : ni l'étal, ni le coffre RPG

it('aucun objet du lot n\'est à l\'étal, ni tiré d\'un coffre d\'artefact RPG, même si toutes les boîtes sont admises', function () {
    $partie = e4oPartie($this, e4oCampagne());
    $ids = e4oIds();

    $etal = collect(app(PhaseMarche::class)->etal($partie['groupe']));
    expect($etal)->not->toBeEmpty()
        ->and($etal->pluck('objet_id')->map(fn ($id) => (int) $id)->intersect($ids)->values()->all())->toBe([]);

    $partie['groupe']->update(['boites_bestiaire' => DemarreurQuete::BOITES_THEMATIQUES, 'origine_boites' => 'manuel']);
    $choisir = new ReflectionMethod(DeckFouille::class, 'choisirArtefact');
    $tires = [];
    for ($graine = 1; $graine <= 80; $graine++) {
        $tires[] = $choisir->invoke(app(DeckFouille::class), $partie['groupe']->fresh(), new PrngLineaire($graine));
    }
    $tires = array_values(array_filter($tires, fn ($id) => $id !== null));

    expect($tires)->not->toBeEmpty()
        ->and(array_values(array_intersect($tires, $ids)))->toBe([]);
});

it('la durée « fin de la quête » est déclarée une fois, avec son libellé et son déclencheur de fin', function () {
    expect(DureeEffet::toutes())->toContain(DureeEffet::FIN_DE_QUETE)
        ->and(DureeEffet::libelle(DureeEffet::FIN_DE_QUETE))->toBe('jusqu\'à la fin de la quête')
        ->and(DureeEffet::libelleFin(DureeEffet::FIN_DE_QUETE))->toBe('prend fin : la quête est terminée');
});
