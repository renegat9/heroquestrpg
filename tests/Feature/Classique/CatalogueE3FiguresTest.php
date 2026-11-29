<?php

declare(strict_types=1);

use App\Models\GabaritQuete;
use App\Models\Groupe;
use App\Models\Mercenaire;
use App\Models\Monstre;
use App\Models\Quete;
use App\Partie\Arene\GroupesArene;
use App\Partie\BestiaireGroupe;
use App\Partie\Classique\CatalogueConstructeur;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\DemarreurQuete;
use App\Partie\MonstreErrant;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\GabaritQueteSeeder;
use Database\Seeders\MercenaireSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\SortDreadSeeder;
use Database\Seeders\SortSeeder;
use Database\Seeders\TerrainSeeder;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LES FIGURES DU LOT E3 (mode classique, 2026-11-28) : monstres ennemis, captif et mercenaires ennemis des livrets.
 *
 * Trois propriétés, prouvées ici et non seulement écrites au seeder :
 *  1. chaque figure est au catalogue du constructeur, avec les stats que le livret donne (page citée au seeder) ;
 *  2. chaque figure se pose dans une quête construite qui valide ;
 *  3. aucune n'entre dans un tirage RPG (rencontre finale, masse, errant, pour tout thème et tout jalon) ni dans l'arène.
 */

/** Les dix figures d'ennemis du lot E3 : nom de catalogue → [déplacement, attaque, défense, Body, Mind], lues sur le livret. */
const FIGURES_E3 = [
    'Sentinelle de pierre' => [6, 1, 2, 2, 0],
    'Momie arcanique' => [6, 4, 4, 4, 0],
    'Voldrung' => [7, 4, 4, 3, 3],
    'Vilor' => [8, 4, 3, 4, 5],
    'Krag' => [7, 5, 5, 4, 3],
    'Kelvinos' => [5, 4, 4, 4, 0],
    'Guerrier du Dread d\'élite' => [7, 5, 5, 3, 3],
    'Estafier ennemi' => [5, 4, 5, 2, 2],
    'Arbalétrier ennemi' => [6, 3, 3, 2, 2],
    'Main de sorcière' => [8, 4, 4, 4, 3],
];

/** Le palier de chaque figure E3 (sous-boss pour les lieutenants nommés, base pour le reste). */
const PALIERS_E3 = [
    'Sentinelle de pierre' => 'base', 'Momie arcanique' => 'base', 'Voldrung' => 'sous_boss', 'Vilor' => 'sous_boss',
    'Krag' => 'sous_boss', 'Kelvinos' => 'sous_boss', 'Guerrier du Dread d\'élite' => 'base', 'Estafier ennemi' => 'base',
    'Arbalétrier ennemi' => 'base', 'Main de sorcière' => 'base',
];

beforeEach(function () {
    $this->seed([
        ClasseHerosSeeder::class, MobilierSeeder::class, MonstreSeeder::class, MercenaireSeeder::class, PiegeSeeder::class,
        TerrainSeeder::class, ObjetSeeder::class, SortSeeder::class, SortDreadSeeder::class, GabaritQueteSeeder::class,
    ]);
});

/** Une campagne d'exemple dont la première quête porte les pièces du test (le plateau est celui de DocumentExemple). */
function campagneE3Fig(array $quete = []): array
{
    $campagne = DocumentExemple::campagne();
    $campagne['prerequis_heros'] = [];
    $campagne['quetes'][0] = array_replace($campagne['quetes'][0], [
        'monstres' => [], 'fin' => ['type' => 'sortir', 'libelle' => 'Ressortir.'],
    ], $quete);

    return $campagne;
}

/** @return list<string> les codes de refus de la validation (vide = la campagne est valide). */
function codesE3Fig(array $campagne): array
{
    return array_column(app(ValidationCampagne::class)->valider($campagne), 'code');
}

/**
 * Les créatures qu'un jalon de RPG achète pour un bestiaire donné : la méthode PRIVÉE de la rencontre, lue par réflexion
 * (même patron que `ThemeCryptTest`). Budget large, pour que la masse et les forts aient de quoi tirer.
 *
 * @return list<string>
 */
function achatsRpgE3Fig(string $typeJalon, BestiaireGroupe $bestiaire, int $position, int $graine): array
{
    $demarreur = app(DemarreurQuete::class);
    $methode = new ReflectionMethod($demarreur, 'acheterMonstres');
    $methode->setAccessible(true);
    $structure = GabaritQuete::where('type_jalon', $typeJalon)->firstOrFail()->structure;

    return collect($methode->invoke($demarreur, $structure, 60, 12, $position, $graine, $bestiaire))
        ->map(fn (Monstre $m) => $m->nom_base)->all();
}

it('porte chaque figure E3 avec les stats que le livret donne, au palier prévu', function () {
    foreach (FIGURES_E3 as $nom => [$deplacement, $attaque, $defense, $body, $mind]) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();

        expect([$m->deplacement, $m->attaque, $m->defense, $m->pv_body, $m->pv_mind])
            ->toBe([$deplacement, $attaque, $defense, $body, $mind], "{$nom} : bloc de stats")
            ->and($m->tier)->toBe(PALIERS_E3[$nom], "{$nom} : palier");
    }

    // L'archer : tir à 3 dés (distance), 1 dé au contact (le livret : « 3 Attack dice … 1 Attack die against adjacent targets »).
    $sentinelle = Monstre::where('nom_base', 'Sentinelle de pierre')->firstOrFail();
    expect($sentinelle->portee)->toBe('distance')
        ->and((int) $sentinelle->attaque_distance)->toBe(3);
});

it('lit les mercenaires ennemis dans la table des mercenaires, sans en recopier les valeurs', function () {
    $estafier = Mercenaire::where('nom', 'Estafier')->firstOrFail();
    $arbalétrier = Mercenaire::where('nom', 'Arbalétrier')->firstOrFail();
    $monstreE = Monstre::where('nom_base', 'Estafier ennemi')->firstOrFail();
    $monstreA = Monstre::where('nom_base', 'Arbalétrier ennemi')->firstOrFail();

    // La règle du livret : un mercenaire posé sur la carte EST un monstre de Zargon, aux valeurs de sa carte.
    expect([$monstreE->deplacement, $monstreE->attaque, $monstreE->defense, $monstreE->pv_body, $monstreE->pv_mind])
        ->toBe([(int) $estafier->deplacement, (int) $estafier->attaque, (int) $estafier->defense, (int) $estafier->pv_body, (int) $estafier->pv_mind]);

    expect([$monstreA->deplacement, $monstreA->attaque, $monstreA->defense, $monstreA->pv_body, $monstreA->pv_mind])
        ->toBe([(int) $arbalétrier->deplacement, (int) $arbalétrier->attaque, (int) $arbalétrier->defense, (int) $arbalétrier->pv_body, (int) $arbalétrier->pv_mind])
        ->and($monstreA->portee)->toBe('distance')
        ->and((int) $monstreA->attaque_distance)->toBe((int) $arbalétrier->attaque_distance);
});

it('donne à Voldrung la fiche du Dread Warrior, comme le livret le lui demande (« Voldrung is a Dread Warrior »)', function () {
    $voldrung = Monstre::where('nom_base', 'Voldrung')->firstOrFail();
    $guerrier = Monstre::where('nom_base', 'Guerrier du Chaos')->firstOrFail();

    expect([$voldrung->deplacement, $voldrung->attaque, $voldrung->defense, $voldrung->pv_body, $voldrung->pv_mind])
        ->toBe([$guerrier->deplacement, $guerrier->attaque, $guerrier->defense, $guerrier->pv_body, $guerrier->pv_mind]);
});

it('porte la boîte de son livret, et un cout nul : jamais achetée ni errante par le RPG', function () {
    $boites = [
        'Sentinelle de pierre' => 'jungles_delthrak', 'Momie arcanique' => 'jungles_delthrak', 'Voldrung' => 'jungles_delthrak',
        'Vilor' => 'horreur_des_glaces', 'Krag' => 'horreur_des_glaces', 'Kelvinos' => 'horreur_des_glaces',
        'Arbalétrier ennemi' => 'horreur_des_glaces', 'Guerrier du Dread d\'élite' => 'wizards_of_morcar',
        'Estafier ennemi' => 'wizards_of_morcar', 'Main de sorcière' => 'first_light',
    ];

    foreach ($boites as $nom => $boite) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();

        expect($m->boite)->toBe($boite, "{$nom} : boîte du livret qui l'imprime")
            ->and(in_array($boite, DemarreurQuete::BOITES_THEMATIQUES, true))->toBeTrue("{$boite} : boîte du thème")
            ->and((int) $m->cout)->toBe(0, "{$nom} : cout nul, donc ni achetée (masse, forts, rencontre finale) ni errante");
    }

    expect(array_keys($boites))->toEqualCanonicalizing(array_keys(FIGURES_E3));
});

it('garde ses lanceurs : répertoire déclaré, porté par la bonne figure, palier levé quand le livret donne le répertoire entier', function () {
    $repertoires = [
        'momie_arcanique' => ['Momie arcanique', ['Canaliser l\'Effroi', 'Étreinte des Ronces', 'Boule de Flammes'], false],
        'voldrung' => ['Voldrung', ['Étreinte des Ronces', 'Frayeur', 'Éclair de Chaos', 'Invocation de morts-vivants'], true],
        'vilor' => ['Vilor', ['Morsure de Froid', 'Tempête de Glace', 'Éclair de Chaos', 'Sommeil', 'Tourmente'], true],
    ];

    foreach ($repertoires as $archetype => [$porteur, $sorts, $complet]) {
        expect(config("archetypes_lanceurs.{$archetype}.porteur"))->toBe($porteur)
            ->and(config("archetypes_lanceurs.{$archetype}.sorts"))->toBe($sorts);

        $m = Monstre::where('nom_base', $porteur)->firstOrFail();
        expect($m->archetype_lanceur)->toBe($archetype)
            ->and(in_array('repertoire_complet', (array) $m->capacites, true))->toBe($complet, "{$porteur} : répertoire entier");

        // Chaque sort du répertoire est un sort de Dread du catalogue.
        foreach ($sorts as $sort) {
            expect(\App\Models\SortDread::where('nom', $sort)->exists())->toBeTrue("{$sort} : absent du catalogue sorts_dread");
        }
    }
});

it('pose le captif Revelroot comme captif figurine du classique, de la carte du livret, et le réserve au classique', function () {
    $r = Mercenaire::where('nom', 'Revelroot')->firstOrFail();

    expect([(int) $r->deplacement, (int) $r->attaque, (int) $r->defense, (int) $r->pv_body, (int) $r->pv_mind])->toBe([8, 0, 3, 2, 1])
        ->and($r->captif)->toBeTrue()
        ->and($r->mode_captif)->toBe(Mercenaire::MODE_CAPTIF_FIGURINE)
        ->and($r->octroi_seul)->toBeTrue()
        ->and(Mercenaire::RESERVES_AU_CLASSIQUE)->toContain('Revelroot');
});

it('se pose par son slug dans une quête construite qui valide, pour chaque figure E3', function (string $nom) {
    $slug = CatalogueConstructeur::slug($nom);
    expect(app(CatalogueConstructeur::class)->contient('monstres', $slug))->toBeTrue("« {$slug} » absent du catalogue du constructeur");

    $campagne = campagneE3Fig(['monstres' => [['slug' => $slug, 'x' => 9, 'y' => 3]]]);

    expect(codesE3Fig($campagne))->toBe([]);
})->with(array_keys(FIGURES_E3));

it('pose l\'Arbalétrier ennemi IMMOBILE (« does not move »), la reddition à la pose, et la quête valide', function () {
    $campagne = campagneE3Fig(['monstres' => [[
        'slug' => CatalogueConstructeur::slug('Arbalétrier ennemi'), 'x' => 9, 'y' => 3,
        'deplacement' => 0, 'se_rend' => [],
    ]]]);

    expect(codesE3Fig($campagne))->toBe([]);
});

it('pose le captif Revelroot dans une quête construite qui valide', function () {
    $campagne = campagneE3Fig(['captif' => ['mercenaire' => 'revelroot', 'x' => 9, 'y' => 3]]);

    expect(codesE3Fig($campagne))->toBe([]);
});

it('ne tire AUCUNE figure E3 dans la rencontre RPG : tout thème, tout jalon, plusieurs graines et positions', function () {
    $types = GabaritQuete::query()->orderBy('id')->pluck('type_jalon')->unique()->values()->all();

    // Le bestiaire de base seul, puis chaque thème deux fois : en rotation (préférence) et coché seul (filtre).
    $bestiaires = [BestiaireGroupe::manuel([])];
    foreach (DemarreurQuete::BOITES_THEMATIQUES as $boite) {
        $bestiaires[] = BestiaireGroupe::auto($boite);
        $bestiaires[] = BestiaireGroupe::manuel([$boite]);
    }

    $tires = [];
    foreach ($bestiaires as $bestiaire) {
        foreach ($types as $type) {
            foreach ([1, 4, 7] as $position) {
                foreach ([0, 4] as $graine) {
                    array_push($tires, ...achatsRpgE3Fig($type, $bestiaire, $position, $graine));
                }
            }
        }
    }

    expect($tires)->not->toBeEmpty('le tirage RPG doit produire des créatures, sinon le test ne prouve rien')
        ->and(array_values(array_intersect($tires, array_keys(FIGURES_E3))))->toBe([]);
});

it('ne tire AUCUNE figure E3 comme monstre errant de la quête RPG, pour tout thème et toute position d\'arc', function () {
    $bestiaires = [[]];
    foreach (DemarreurQuete::BOITES_THEMATIQUES as $boite) {
        $bestiaires[] = [$boite];
    }

    $errants = [];
    foreach ($bestiaires as $boites) {
        // Attributs posés un à un : `Groupe` et `Quete` ne sont pas sauvés, et le filtre de masse ne lit que ces colonnes.
        $groupe = new Groupe();
        $groupe->boites_bestiaire = $boites;
        $groupe->origine_boites = BestiaireGroupe::MODE_MANUEL;
        foreach ([1, 3, 6] as $position) {
            $quete = new Quete();
            $quete->position_arc = $position;
            $quete->groupe_id = 1;
            $quete->setRelation('groupe', $groupe);
            $errant = app(MonstreErrant::class)->deLaQuete($quete);
            if ($errant !== null) {
                $errants[] = $errant->nom_base;
            }
        }
    }

    expect($errants)->not->toBeEmpty()
        ->and(array_values(array_intersect($errants, array_keys(FIGURES_E3))))->toBe([]);
});

it('n\'entre dans aucun roster de l\'arène : ni le tournoi, ni le Monster vs Monster', function () {
    expect(array_values(array_intersect(GroupesArene::ROSTER_DEFENDER, array_keys(FIGURES_E3))))->toBe([]);

    $roster = app(GroupesArene::class)->monstresDuRoster()->pluck('nom_base')->all();
    expect(array_values(array_intersect($roster, array_keys(FIGURES_E3))))->toBe([]);
});

it('lot E3 : les figures réservées au classique existent toutes et la fiche de boîte du RPG ne les annonce pas', function () {
    $this->seed(\Database\Seeders\MonstreSeeder::class);
    $noms = \App\Models\Monstre::query()->pluck('nom_base')->all();
    foreach (\App\Models\Monstre::RESERVES_AU_CLASSIQUE as $nom) {
        expect($noms)->toContain($nom);
    }
    $annonces = collect(app(\App\Partie\CatalogueExtensions::class)->fiches())
        ->flatMap(fn (array $f) => [...$f['boss'], ...$f['sous_boss'], ...$f['base']])->all();
    expect(array_intersect($annonces, \App\Models\Monstre::RESERVES_AU_CLASSIQUE))->toBe([]);
});
