<?php

declare(strict_types=1);

use App\Models\Monstre;
use App\Partie\EffetsGlobauxQuete;
use Database\Seeders\MonstreSeeder;

/**
 * Provenance du BESTIAIRE (reference/16_armurerie.md §4.4-4.6).
 *
 * Trois origines, et elles ne doivent pas se mélanger :
 *
 *  1. les **8 monstres de base + l'Abomination**, dont les stats viennent
 *     désormais des CARTES OFFICIELLES scannées par René
 *     (`reference/20_cartes_monstres.md`, 2026-10-05) — « Valeurs des
 *     cartes, partout ». `sjeng-monsters.pdf` (Ye Olde Inn) les avait sourcées
 *     en premier le 2026-08-09 et reste confirmé sur 3/8 (Gobelin, Squelette,
 *     Orque) ; les cartes CORRIGENT les 4 autres (Zombie, Momie, Guerrier du
 *     Chaos, Gargouille) et ajoutent l'Abomination, jusque-là `⚠ non trouvé` ;
 *  2. les **créatures d'extension**, dont les stats viennent des LIVRETS
 *     officiels via `reference/18_extensions.md` — meilleure source que les
 *     cartes de fans, qui divergent sur plusieurs valeurs ;
 *  3. nos **créations** (Champion, Liche, Seigneur…), qui n'ont pas de carte et
 *     n'en auront pas.
 *
 * Ce fichier fige (1) et (2) : ce sont les seules valeurs opposables, et rien
 * ne doit les faire dériver en silence.
 */
beforeEach(function () {
    $this->seed([MonstreSeeder::class]);
});

/** [déplacement, attaque, défense, body, mind] du catalogue, par nom. */
function statsDe(string $nom): array
{
    $m = Monstre::where('nom_base', $nom)->firstOrFail();

    return [$m->deplacement, $m->attaque, $m->defense, $m->pv_body, $m->pv_mind];
}

it('porte les 8 monstres de base + l\'Abomination exactement comme leurs cartes officielles (reference/20, scans de René 2026-10-05)', function () {
    // Décision de René, 2026-10-05 : « Valeurs des cartes, partout ». Confirme
    // Gobelin/Squelette/Orque contre `sjeng-monsters.pdf`, CORRIGE Zombie/
    // Momie/Guerrier du Chaos/Gargouille, et ajoute l'Abomination — monstre
    // de la boîte de BASE (LR p. 4), plus `⚠ non trouvé`.
    $cartes = [
        'Gobelin' => [10, 2, 1, 1, 1],
        'Squelette' => [6, 2, 2, 1, 0],
        'Zombie' => [5, 2, 3, 1, 0],             // carte : Déplacement 5 (était 4)
        'Orque' => [8, 3, 2, 1, 2],
        'Fimir' => [6, 3, 3, 1, 3],               // nom 1989, pas de carte 2021
        'Momie' => [4, 3, 4, 2, 0],               // carte : Body 2 (était 1)
        'Guerrier du Chaos' => [7, 4, 4, 3, 3],   // carte : Déplacement 7/Attaque 4/Body 3 (était 6/3/1)
        'Gargouille' => [6, 4, 5, 3, 4],          // carte : Défense 5/Body 3 (était 4/1)
        'Abomination' => [6, 3, 3, 2, 3],         // carte, jusque-là absente du catalogue
    ];

    foreach ($cartes as $nom => $attendu) {
        expect(statsDe($nom))->toBe($attendu, "{$nom} : bloc de stats");
    }

    $abomination = Monstre::where('nom_base', 'Abomination')->firstOrFail();
    expect($abomination->tier)->toBe('base')
        ->and($abomination->boite)->toBe('base', 'Abomination : monstre de la boîte de base, comme les 7 autres')
        ->and((array) $abomination->capacites)->toBe([], 'Abomination : aucun texte de capacité sur la carte');
});

// ⚠ PRINCIPE ABANDONNÉ le 2026-10-05 (René) : il y avait ici un test
// « donne 1 SEUL point de Body à tout monstre de base, comme au plateau ».
// Les cartes officielles le contredisent directement — Momie 2, Guerrier du
// Chaos 3, Gargouille 3 — donc ce n'était pas une règle du plateau, c'était ce
// qu'un PDF de fan à 1 Body partout laissait croire. Voir
// `docs/regles/bestiaire-et-rencontres.md` pour ce qui remplace ce garde-fou
// (le `cout`, pas le tier) et le test ci-dessous, qui porte la même intention
// — ne jamais remettre dans le tas des « faibles » un monstre trop endurant
// pour y figurer plusieurs fois — par le mécanisme qui existe réellement.

it('porte les créatures d\'extension telles que les livrets les chiffrent', function () {
    // Valeurs de reference/18_extensions.md, tirées des livrets Hasbro. Quand
    // les cartes de fans divergent (Gremlin des glaces à 2 Body, Ours polaire à
    // 3+3), c'est le LIVRET qui gagne — règle du doc 16.
    $livrets = [
        // Rise of the Dread Moon
        'Cultiste du Dread' => [7, 2, 2, 1, 2],
        'Assassin' => [10, 5, 3, 2, 3],
        'Garde-mage' => [8, 4, 4, 3, 3],
        'Spectre' => [8, 3, 3, 1, 0],
        // The Mage of the Mirror
        'Guerrier elfe' => [6, 4, 3, 3, 2],
        'Loup géant' => [9, 6, 3, 5, 1],
        // Lot E4 (2026-11-28) : le loup-garou de la quête 7 (règle 15 : « Use the giant wolf figures ») — les valeurs du loup géant.
        'Loup-garou' => [9, 6, 3, 5, 1],
        // Sinestra, l'archemage (boss final, quête 9 — p. 33). ⚠ Mind 9 : la
        // plus haute valeur du bestiaire, et c'est la fiche qui le dit.
        'Archimage elfe' => [8, 4, 4, 4, 9],
        'Ogre' => [4, 6, 4, 5, 2],
        // The Frozen Horror
        'Gremlin des glaces' => [10, 2, 3, 3, 3],
        'Yéti' => [8, 3, 3, 5, 2],
        'Horreur des Glaces' => [8, 5, 4, 6, 4],
        // Against the Ogre Horde
        'Ogre guerrier' => [6, 5, 4, 5, 1],
        'Ogre champion' => [6, 5, 4, 6, 1],
        'Ogre commandant' => [4, 6, 5, 6, 2],
        'Seigneur ogre' => [4, 6, 6, 10, 5],
        // Les trois Sorciers du Dread (F9528 p. 31, 35, 37 — blocs relus sur le RENDU PNG des pages).
        'Nexrael' => [8, 3, 4, 1, 5],
        'Xenloth' => [6, 2, 4, 1, 4],
        'Festral' => [6, 4, 5, 3, 8],
        // Jungles of Delthrak
        // Lot E4 (2026-11-28) : les gardiens du réservoir, quête 11 note E (« Movement 6 · Attack 5 dice · Defend 4 dice · Body 3 · Mind 0 »).
        'Gardien du réservoir' => [6, 5, 4, 3, 0],
        'Rejeton putride' => [3, 0, 0, 1, 0],
        'Tisseur putride' => [7, 2, 2, 1, 2],
        'Crâne putride' => [6, 3, 2, 2, 0],
        'Raptor' => [8, 3, 2, 2, 3],
        'Rampant putride' => [7, 4, 4, 3, 4],
        'Serpent géant' => [8, 4, 3, 6, 3],
        'Singe géant' => [8, 4, 3, 7, 5],
        // Prophecy of Telor — quête 12 (G0052 p. 31), relu sur le rendu PNG : MOVEMENT/ATTACK/DEFEND/BODY/MIND.
        'Fellmarak le Roi Sorcier' => [8, 5, 4, 6, 6],
        // Return of the Witch Lord (F4193, chantier 2026-10-23) — lues sur le livret, `reference/18` §Witch Lord.
        'Cavalier-esprit' => [8, 4, 4, 3, 3],   // p. 11
        'Garde du Dread' => [8, 4, 6, 3, 3],    // p. 25 (et First Light, quête 4, PDF 11 : même bloc, rendu PNG relu)
        // First Light (quête 9, PDF 18) : le général de Qwindrak a SON bloc, relu sur le rendu PNG (l'OCR lisait « 5 a »).
        'Abraxus' => [8, 4, 5, 3, 3],
        'Skulmar' => [8, 5, 6, 3, 4],           // p. 21
        'Kessandria' => [6, 4, 6, 3, 4],        // p. 25
        'Seigneur Sorcier' => [10, 5, 6, 4, 5], // p. 27 (relevé par rapport au jeu de base)
        // Spirit Queen's Torment (G0053, chantier EXT-SPIRIT, 2026-10-23) : « stats of a Dread Warrior, with 1 additional
        // Defend die » (p. 11) et « a Dread Warrior with 6 Body Points » (p. 33). Le Dread Warrior est la carte officielle
        // (7/4/4/3/3, `reference/20_cartes_monstres.md` p03), pas le paquet de fan de l'ancien plan (6/3/4/1/3).
        'Kavra' => [7, 4, 5, 3, 3],                     // p. 11
        'Nelath, la Reine des Esprits' => [7, 4, 4, 6, 3], // p. 33
    ];

    foreach ($livrets as $nom => $attendu) {
        expect(statsDe($nom))->toBe($attendu, "{$nom} : bloc de stats");
    }
});

it('déclare ses DIVERGENCES de stat, une par une, avec leur raison', function () {
    // ⚠ Ce projet ne seede pas une valeur que les livrets ne sourcent pas. Quand
    // il s'en écarte quand même, l'écart doit être NOMMÉ ici — sans quoi le
    // tableau du dessus se contenterait d'enregistrer la dérive au lieu de la
    // signaler. Une divergence déclarée est un arbitrage ; une divergence
    // silencieuse est un bug qui a l'air d'une donnée.
    $divergences = [
        // Vide depuis le 2026-10-24 : la seule divergence déclarée (Défense 3 du Dread Wraith, René 2026-09-04) est partie avec
        // l'Ombre du Dread, retirée du catalogue ; Magrian garde le livret (« laisse Magrian comme il est dans le livret »).
    ];

    // Aucune divergence déclarée à ce jour : le jour où il en faut une, elle s'ajoute ci-dessus, avec sa raison.
    expect($divergences)->toBe([]);

    foreach ($divergences as $nom => $ecart) {
        expect(statsDe($nom))->toBe($ecart['chez_nous'], "{$nom} : la divergence déclarée n'est plus celle du catalogue");
        expect($ecart['chez_nous'])->not->toBe($ecart['livret'], "{$nom} : plus aucune divergence — retirer l'entrée");
        expect($ecart['raison'])->not->toBeEmpty("{$nom} : divergence sans raison écrite");
    }
});

it('porte le Dragon de First Light exactement comme sa carte', function () {
    // Source : carte de monstre « Dragon » photographiée par René
    // (2026-09-30), © 2024 Hasbro — reference/18_extensions.md §6.1bis.
    // « Move 10 · Attack 5 dés · Defend 5 dés · Body 7 · Mind 6. »
    $dragon = Monstre::where('nom_base', 'Dragon')->firstOrFail();

    expect(statsDe('Dragon'))->toBe([10, 5, 5, 7, 6])
        ->and($dragon->tier)->toBe('boss')
        ->and($dragon->boite)->toBe('first_light')
        ->and($dragon->emprise())->toBe(['l' => 1, 'h' => 2], 'Dragon : grand monstre, 2 cases');

    // « The dragon uses Draconic Flight and may cast Ball of Flame at
    // will. » — un seul sort, pas un répertoire de sorcier nommé (voir le
    // commentaire du Champion dans MonstreSeeder), et ce sort échappe au
    // compteur d'usages POUR CE MONSTRE SEUL.
    expect($dragon->archetype_lanceur)->toBeNull()
        ->and($dragon->sorts_dread)->toBe(['Boule de Flammes'])
        ->and(app(App\Partie\MoteurDread::class)->sortAVolonte(
            tap(new App\Models\InstanceMonstre, fn ($i) => $i->setRelation('monstre', $dragon)),
        ))->toBe('Boule de Flammes');
});

it('donne aux créatures à distance leur attaque de tir ET leur malus au contact', function () {
    // « Attack 4 (1 si adjacent) » : deux valeurs distinctes, pas une.
    // L'Orque archer (Against the Ogre Horde p. 8, Q6) a rejoint les deux
    // archers de Jungles le 2026-10-02 ; tous trois suivent leurs boîtes depuis le 2026-11-06.
    foreach (['Archer elfe' => 4, 'Gobelin archer' => 2, 'Archer squelette' => 2, 'Orque archer' => 3] as $nom => $tir) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();

        expect($m->portee)->toBe('distance', "{$nom} : portée")
            ->and((int) $m->attaque_distance)->toBe($tir, "{$nom} : dés en tir")
            ->and((int) $m->attaque)->toBeLessThan($tir, "{$nom} : doit perdre des dés au contact");
    }
});

it('dérive la variante À DISTANCE (Q6) de son monstre de base, rangée dans les boîtes qui l\'impriment', function () {
    // Against the Ogre Horde p. 8, verbatim : « Zargon may place a standard
    // monster or a ranged version of that same monster type (in this quest
    // pack, that means skeletons, orcs, and goblins). A ranged monster rolls
    // Attack dice equal to their standard attack score against any
    // non-adjacent target in their line of sight. If their target is
    // adjacent, they roll 1 Attack die. »
    $liens = [
        'Gobelin archer' => 'Gobelin',
        'Archer squelette' => 'Squelette',
        'Orque archer' => 'Orque',
    ];
    $boitesAttendues = [
        'Gobelin archer' => ['horde_ogre', 'jungles_delthrak'],
        'Archer squelette' => ['horde_ogre', 'jungles_delthrak'],
        'Orque archer' => ['horde_ogre'],
    ];

    foreach ($liens as $nomVariante => $nomBase) {
        $variante = Monstre::where('nom_base', $nomVariante)->firstOrFail();
        $base = Monstre::where('nom_base', $nomBase)->firstOrFail();

        // Le LIEN est déclaré, pas déduit d'une convention de nommage.
        expect($variante->variante_distance_de)->toBe($nomBase, "{$nomVariante} : lien vers sa base")
            ->and($variante->estVarianteDistance())->toBeTrue()
            // La FORMULE : même déplacement/défense/Body/Mind que la base…
            ->and($variante->deplacement)->toBe($base->deplacement, "{$nomVariante} : déplacement")
            ->and($variante->defense)->toBe($base->defense, "{$nomVariante} : défense")
            ->and($variante->pv_body)->toBe($base->pv_body, "{$nomVariante} : Body")
            ->and($variante->pv_mind)->toBe($base->pv_mind, "{$nomVariante} : Mind")
            // …1 SEUL dé au contact…
            ->and((int) $variante->attaque)->toBe(1, "{$nomVariante} : attaque au contact")
            // …et les dés d'attaque STANDARD de la base, à distance.
            ->and((int) $variante->attaque_distance)->toBe((int) $base->attaque, "{$nomVariante} : attaque à distance = attaque standard de la base");

        // LES BOÎTES QUI IMPRIMENT LA FIGURINE (René, 2026-11-06), plus « générique » comme le voulait Q6 : Ogre Horde
        // (contenu p. 3) pour les trois, Jungles of Delthrak (contenu p. 2) pour le gobelin et le squelette.
        expect($variante->boites())->toBe($boitesAttendues[$nomVariante], "{$nomVariante} : boîtes qui l'impriment");
    }

    // Le monstre de base lui-même n'est PAS une variante.
    expect(Monstre::where('nom_base', 'Orque')->firstOrFail()->estVarianteDistance())->toBeFalse();
});

it('n\'accorde aucune capacité que le moteur n\'applique pas', function () {
    // Même règle que pour les clés d'objet : une capacité déclarée sans lecteur
    // est une promesse faite au joueur que rien ne tient. Les traits des
    // extensions qu'on ne sait pas porter (Agile, Venomous, Spawn…) sont donc
    // ABSENTS du seeder, et documentés en reference/16 §4.6.
    $implementees = ['invocation', 'frappe_de_zone', 'regeneration',
        'resistance_magique', 'charge', 'deux_attaques', 'vol', 'peur',
        // Mots-clés de Jungles of Delthrak, portés le 2026-08-10…
        'agile', 'venimeux', 'tacticien', 'racines_entravantes', 'spawn', 's_accroche',
        // …et l'éthéré de Rise of the Dread Moon.
        'ethere',
        // The Frozen Horror (doc 18 §2, plan glace phase 3) : l'étreinte du
        // Yéti (`ResolveurTour::resoudreAttaqueMonstre()`/`jouerMonstre()`/
        // `saignerParConditions()`) et le vol du Gremlin des glaces
        // (`MoteurDread::voler()`).
        'etreinte', 'vol_objet',
        // First Light (carte Dragon, 2026-09-30) : `vol_draconique` (Draconic
        // Flight — `MoteurDread::tourDraconique()`) et `sort_a_volonte`
        // (Boule de Flammes sans compteur d'usage pour ce monstre seul —
        // `MoteurDread::sortAVolonte()`).
        'vol_draconique', 'sort_a_volonte',
        // MONSTRE À PHASES (chantier transverse 2026-10-04, Against the Ogre
        // Horde p. 6) : `increvable_une_fois` (Sir Ragnar — « the first time
        // […] reduced to 0, instead reduced to 1 »), `reactions_defense`
        // (Resilience/Demon Wings — `ignore_degats_attaque`, UNIQUE mécanique
        // portée de cette famille pour l'instant) et `recompense_reddition`
        // (Gruzbella vaincue : « elle s'incline » et paie 1000 po au lieu de
        // mourir). Les trois sont lues à l'UNIQUE point de passage de la mort
        // d'un monstre, `MoteurDegats::infligerAMonstre()`.
        'increvable_une_fois', 'reactions_defense', 'recompense_reddition',
        // Assassin (Rise of the Dread Moon, carte scannée 2026-10-05, « Each
        // Assassin may attack diagonally. ») : troisième lecteur du mot-clé
        // déjà porté pour les armes longues et les mercenaires —
        // `ResolveurTour::jouerMonstre()` (`$diagonalesMonstre`).
        'attaque_diagonale',
        // Wizards of Morcar, les Sorciers du Dread (G1504 p. 10) : « Each spell may
        // only be used once per quest » — `MoteurDread::reinitialiserUsagesInstance()`
        // / `sortsLancables()` / `consommerUsage()`. Aussi Nelath (René, 2026-10-29).
        'sorts_uniques',
        // Wizards of Morcar, vague 2B : l'embuscade du Dreadshifter
        // (`MoteurEmbuscade`, déclencheur de la carte) et le coup de corne du
        // Minotaure (`ResolveurTour::coupsDeCorne()`).
        'embuscade', 'coup_de_corne',
        // Jungles of Delthrak, Gruulob (2026-10-09) : le TIR AU CHOIX d'un monstre de
        // mêlée (`Monstre::aTirAuChoix()`, lu par `ResolveurTour::jouerMonstre()`) et
        // l'EFFET GLOBAL de quête (`EffetsGlobauxQuete`, lu par
        // `InstanceMonstre::bonusEffetGlobalQuete()`).
        'tir_au_choix', 'effet_global_quete',
        // Against the Ogre Horde, les Sorciers du Dread (F9528 p. 31, 35, 37) : la RÉSERVE DE CARTES par sort
        // (`CartesDread`, lue par `MoteurDread::reinitialiserUsagesInstance()` / `consommerUsage()` /
        // `sortsLancables()`) et la GARDE PERSONNELLE de Festral (`GardePersonnelle`, lue par
        // `InstanceMonstre::statDeBase()`). `SortsOgreHordeTest` les confronte aux données dans les deux sens.
        'reserve_cartes', 'garde_personnelle',
        // Le MOUVEMENT APRÈS UN SORT (F9528 p. 10, 2026-10-16) : la marche qui suit le lancer d'un Sorcier de l'Ogre Horde,
        // lue par `ResolveurTour::avancerApresSortDread()` ; `SortsOgreHordeTest` la joue en jeu.
        'mouvement_apres_sort',
        // Le patron TOURELLE et les adversaires nommés de Jungles of Delthrak (René, 2026-10-15) :
        // le vocabulaire fermé `MotsClesAdversaires` dit, clé par clé, QUEL lecteur les applique ;
        // `AdversairesNommesTest` le confronte aux données dans les deux sens.
        ...\App\Engine\MotsClesAdversaires::cles()];

    $inconnues = collect(Monstre::all())
        ->flatMap(fn (Monstre $m) => array_map(
            fn ($cle, $valeur) => is_int($cle) ? $valeur : $cle,
            array_keys((array) $m->capacites),
            (array) $m->capacites,
        ))
        ->unique()
        ->reject(fn ($c) => in_array($c, $implementees, true))
        ->values()
        ->all();

    expect($inconnues)->toBe([], 'capacité(s) sans lecteur : '.implode(', ', $inconnues));
});

it('n\'accorde à l\'intérieur de `reactions_defense` que des mécaniques que le moteur applique', function () {
    // Même registre, un niveau plus bas : `reactions_defense` elle-même est
    // déclarée ci-dessus, mais rien n'empêchait d'y glisser un nom sans lecteur
    // — EXACTEMENT le défaut que ce fichier traque pour `capacites` elle-même.
    // La liste des noms lus est `MotsClesReactionMj::CAPACITES` (elle n'était
    // qu'un tableau en dur ici) : `ignore_degats_attaque` (`MoteurDegats`), puis
    // `annule_sort_ciblant` et `rompt_sort_actif` (`ReactionsMj`, 2026-10-15).
    // *Deflect* reste nommée dans `NON_IMPLEMENTEES`, absente du catalogue
    // (`ReactionsMjTest` le vérifie) — voir `docs/regles/bestiaire-et-rencontres.md`.
    $implementees = array_keys(\App\Engine\MotsClesReactionMj::CAPACITES);

    $inconnues = collect(Monstre::all())
        ->flatMap(fn (Monstre $m) => (array) data_get($m->capacites, 'reactions_defense', []))
        ->unique()
        ->reject(fn ($c) => in_array($c, $implementees, true))
        ->values()
        ->all();

    expect($inconnues)->toBe([], 'mécanique(s) réactive(s) sans lecteur : '.implode(', ', $inconnues));
});

it('chaîne un monstre à PHASES sans trou, et termine la chaîne', function () {
    // Registre testé DANS LES DEUX SENS (hard rule) : tout `phase_suivante`
    // déclaré nomme une ligne qui EXISTE, et toute chaîne se termine (pas de
    // boucle, pas de maillon qui pointe vers du vide).
    $phases = Monstre::whereNotNull('phase_suivante')->pluck('phase_suivante', 'nom_base');

    foreach ($phases as $nomBase => $suivante) {
        expect(Monstre::where('nom_base', $suivante)->exists())
            ->toBeTrue("{$nomBase} : sa phase suivante « {$suivante} » n'existe pas au catalogue.");
    }

    // Chaque chaîne connue se termine en un nombre BORNÉ d'étapes (3 au plus,
    // Gretzl/Gruzbella) — une boucle infinie planterait ce test, jamais le jeu.
    foreach (['Gruzbella Hammerhand', 'Spawn of the Pit', 'Gretzl la Porte-Fléau', 'Gruulob, Sorcier Gobelin Corrompu'] as $debut) {
        $nom = $debut;
        $vus = [];

        for ($i = 0; $i < 5; $i++) {
            expect(in_array($nom, $vus, true))->toBeFalse("{$debut} : la chaîne de phases boucle sur {$nom}.");
            $vus[] = $nom;
            $nom = Monstre::where('nom_base', $nom)->firstOrFail()->phase_suivante;

            if ($nom === null) {
                break;
            }
        }

        expect($nom)->toBeNull("{$debut} : la chaîne de phases ne se termine jamais.");
    }
});

it('porte les stats de Gruzbella Hammerhand EXACTEMENT comme ses trois phases (Ogre Horde p. 21)', function () {
    // « Confiante 4/6/5/5/4 → Déterminée 5/5/7/5/4 → Imprudente 6/1/8/5/4 »
    // (A/D/M/B/Mi) — Body et Mind identiques aux trois phases, seules
    // l'Attaque, la Défense et le Déplacement bougent.
    expect(statsDe('Gruzbella Hammerhand'))->toBe([5, 4, 6, 5, 4])
        ->and(statsDe('Gruzbella Déterminée'))->toBe([7, 5, 5, 5, 4])
        ->and(statsDe('Gruzbella Imprudente'))->toBe([8, 6, 1, 5, 4]);

    expect(Monstre::where('nom_base', 'Gruzbella Hammerhand')->firstOrFail()->phase_suivante)
        ->toBe('Gruzbella Déterminée')
        ->and(Monstre::where('nom_base', 'Gruzbella Déterminée')->firstOrFail()->phase_suivante)
        ->toBe('Gruzbella Imprudente')
        ->and(Monstre::where('nom_base', 'Gruzbella Imprudente')->firstOrFail()->phase_suivante)
        ->toBeNull();

    // Vaincue, elle s'incline : 1000 po, jamais une vraie mort — DÉCLARÉE
    // SEULEMENT sur la DERNIÈRE phase (c'est là, et seulement là, qu'elle est
    // lue par le point de passage unique).
    expect(Monstre::where('nom_base', 'Gruzbella Imprudente')->firstOrFail()->capacites['recompense_reddition'] ?? null)
        ->toBe(['or' => 1000]);
});

it('porte les stats de Spawn of the Pit EXACTEMENT comme ses deux phases (Ogre Horde p. 21)', function () {
    // « 4/3/6/4/3 → Enraged 5/1/10/6/1 » (A/D/M/B/Mi).
    expect(statsDe('Spawn of the Pit'))->toBe([6, 4, 3, 4, 3])
        ->and(statsDe('Spawn of the Pit déchaîné'))->toBe([10, 5, 1, 6, 1]);

    expect(Monstre::where('nom_base', 'Spawn of the Pit')->firstOrFail()->phase_suivante)
        ->toBe('Spawn of the Pit déchaîné');
});

it('porte les stats de Gretzl la Porte-Fléau EXACTEMENT comme ses trois phases (Jungles of Delthrak q. 12A)', function () {
    // « Phase 1 M6 A4 D3 B5 Mi6 ; Demonspider M8 A5 D4 B4 Mi3 (Agile,
    // Venomous) ; Demonape M8 A6 D2 B6 Mi1 (Agile) ».
    expect(statsDe('Gretzl la Porte-Fléau'))->toBe([6, 4, 3, 5, 6])
        ->and(statsDe('Demonspider'))->toBe([8, 5, 4, 4, 3])
        ->and(statsDe('Demonape'))->toBe([8, 6, 2, 6, 1]);

    $demonspider = Monstre::where('nom_base', 'Demonspider')->firstOrFail();
    expect(in_array('agile', $demonspider->capacites, true))->toBeTrue()
        ->and(in_array('venimeux', $demonspider->capacites, true))->toBeTrue();

    $demonape = Monstre::where('nom_base', 'Demonape')->firstOrFail();
    expect(in_array('agile', $demonape->capacites, true))->toBeTrue();

    // Le répertoire (3 sorts déjà semés) et la défense réactive restent les
    // MÊMES dans les trois phases — « toujours le même monstre ».
    foreach (['Gretzl la Porte-Fléau', 'Demonspider', 'Demonape'] as $nom) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();
        expect($m->archetype_lanceur)->toBe('gretzl_porte_fleau', "{$nom} : archétype de sorts")
            ->and(in_array('ignore_degats_attaque', (array) ($m->capacites['reactions_defense'] ?? []), true))
            ->toBeTrue("{$nom} : Demon Wings")
            // « *Gretzl may choose to fire at range at any hero in her line of
            // sight » — l'astérisque porte sur l'attaque des TROIS formes (p. 35).
            ->and(in_array('tir_au_choix', (array) $m->capacites, true))
            ->toBeTrue("{$nom} : tir au choix");
    }
});

it('porte Gruulob, Sorcier Gobelin Corrompu EXACTEMENT comme ses deux formes (Jungles of Delthrak q. 8, p. 27)', function () {
    // « Gruulob, Blighted Goblin Warlock » : Move 6 · Attack 3 · Defend 4 ·
    // Body 4 · Mind 5 ; « Gruulob, Demon Form » : Move 6 · Attack 4 · Defend 5 ·
    // Body 3 · Mind 4 (livret F9907 p. 27, relu à l'image).
    expect(statsDe('Gruulob, Sorcier Gobelin Corrompu'))->toBe([6, 3, 4, 4, 5])
        ->and(statsDe('Gruulob, Forme Démoniaque'))->toBe([6, 4, 5, 3, 4]);

    $phase1 = Monstre::where('nom_base', 'Gruulob, Sorcier Gobelin Corrompu')->firstOrFail();
    $phase2 = Monstre::where('nom_base', 'Gruulob, Forme Démoniaque')->firstOrFail();

    expect($phase1->phase_suivante)->toBe('Gruulob, Forme Démoniaque')
        ->and($phase2->phase_suivante)->toBeNull()
        ->and($phase1->tier)->toBe('boss')
        ->and($phase1->boite)->toBe('jungles_delthrak')
        // Le répertoire de sorts vaut pour les DEUX formes (« still considered the
        // same monster for game effects such as spells ») : l'archétype est posé
        // sur chacune, comme pour Gretzl.
        ->and($phase1->archetype_lanceur)->toBe('gruulob_sorcier_gobelin')
        ->and($phase2->archetype_lanceur)->toBe('gruulob_sorcier_gobelin');

    // Aucune capacité RÉACTIVE dans le livret (aucune `reactions_defense`). Le TIR AU CHOIX
    // vaut pour les DEUX formes (« In both forms… ») ; l'EFFET GLOBAL de quête pour la
    // première seule — c'est elle qui entre dans la quête, figée au démarrage.
    expect($phase1->aTirAuChoix())->toBeTrue('Gruulob : tir au choix, première forme')
        ->and($phase2->aTirAuChoix())->toBeTrue('Gruulob : tir au choix, forme démoniaque')
        ->and(array_key_exists('reactions_defense', (array) $phase1->capacites))->toBeFalse()
        ->and(array_key_exists('effet_global_quete', (array) $phase2->capacites))->toBeFalse()
        ->and($phase1->capacites['effet_global_quete'] ?? null)->toBe([
            'titre' => 'Les gobelins de Gruulob', 'faction' => 'Gobelin', 'volee' => 'attaque', 'des' => 1,
        ]);

    // Le répertoire tient en TROIS sorts déjà portés par leur carte (Summon Orcs
    // dans sa variante gobeline).
    expect(config('archetypes_lanceurs.gruulob_sorcier_gobelin.sorts'))->toBe([
        'Étreinte des Ronces', 'Canaliser l\'Effroi', 'Invocation de gobelins',
    ]);
});

it('déclare tir_au_choix et effet_global_quete là où le livret les porte, et nulle part ailleurs', function () {
    // Registre testé DANS LES DEUX SENS (hard rule) : chaque clé nommée dans
    // `$implementees` est lue par un moteur (liste ci-dessus), et chaque clé lue est
    // déclarée — ici, exactement sur les lignes que le livret désigne. Une clé qui glisserait
    // sur une autre créature changerait le combat sans que rien ne le dise.
    $tirAuChoix = Monstre::all()->filter(fn (Monstre $m) => $m->aTirAuChoix())->pluck('nom_base')->sort()->values()->all();
    $effets = Monstre::all()
        ->filter(fn (Monstre $m) => is_array($m->capacites) && array_key_exists('effet_global_quete', $m->capacites))
        ->pluck('nom_base')->sort()->values()->all();

    // Gretzl (ses trois formes) : « *Gretzl may choose to fire at range… » (p. 35) ; Bakabri le
    // Cruel (quête 15, p. 41 : « *Bakabri may choose to fire at range at any hero in his line of
    // sight », 2026-10-15).
    expect($tirAuChoix)->toBe(['Bakabri le Cruel', 'Demonape', 'Demonspider', 'Gretzl la Porte-Fléau', 'Gruulob, Forme Démoniaque', 'Gruulob, Sorcier Gobelin Corrompu'])
        ->and($effets)->toBe(['Gruulob, Sorcier Gobelin Corrompu']);
});

it('donne à l\'effet global une faction présente au catalogue, une volée lue et un dé au moins', function () {
    // Même registre, côté PARAMÈTRES : une faction qui ne désigne aucune ligne du catalogue
    // ne toucherait aucun gobelin, et une volée sans lecteur serait une promesse muette.
    $params = Monstre::where('nom_base', 'Gruulob, Sorcier Gobelin Corrompu')->firstOrFail()->capacites['effet_global_quete'];

    expect(Monstre::where('nom_base', $params['faction'])->exists())->toBeTrue("faction « {$params['faction']} » absente du catalogue")
        ->and(EffetsGlobauxQuete::VOLEES)->toContain($params['volee'])
        ->and($params['des'])->toBeGreaterThanOrEqual(1)
        ->and($params['titre'])->not->toBeEmpty();
});

it('donne au Sorcier du Dread (Prophecy of Telor) le répertoire limité par son palier', function () {
    $sorcier = Monstre::where('nom_base', 'Sorcier du Dread')->firstOrFail();

    expect($sorcier->tier)->toBe('sous_boss')
        ->and($sorcier->archetype_lanceur)->toBe('sorcier_dread_telor');

    // Le CATALOGUE déclare les cinq sorts des deux apparitions — c'est le
    // filtre par palier de `MoteurDread::sortsDisponibles()`, pas le
    // catalogue, qui retire les deux sorts `boss` pour un sous-boss.
    expect(config('archetypes_lanceurs.sorcier_dread_telor.sorts'))->toBe([
        'Boule de Flammes', 'Tourmente', 'Frayeur', 'Nuée d\'Effroi', 'Commandement',
    ]);
});

it('porte Fellmarak le Roi Sorcier comme sa fiche de la quête 12, et son répertoire comme celui du livret', function () {
    // G0052 p. 31 : « Fellmarak knows the following Dread spells: Firestorm, Rust, Command, Fear, and Cloud of
    // Dread ». Une seule forme : la fiche ne le fait changer de bloc à aucun moment.
    $f = Monstre::where('nom_base', 'Fellmarak le Roi Sorcier')->firstOrFail();

    expect(statsDe('Fellmarak le Roi Sorcier'))->toBe([8, 5, 4, 6, 6])
        ->and($f->tier)->toBe('boss')
        ->and($f->boite)->toBe('prophecy_telor')
        ->and($f->archetype_lanceur)->toBe('fellmarak_roi_sorcier')
        ->and($f->phase_suivante)->toBeNull('une seule forme')
        ->and(config('archetypes_lanceurs.fellmarak_roi_sorcier.sorts'))->toBe([
            'Tempête de feu', 'Rouille', 'Commandement', 'Frayeur', 'Nuée d\'Effroi',
        ]);
});

it('déclare son ÉCART DE COMPORTEMENT au livret, avec sa raison (Fellmarak, 2026-10-23)', function () {
    // Une divergence de STAT se déclare dans le tableau de `déclare ses DIVERGENCES` : ici la fiche est exacte,
    // c'est le COMPORTEMENT qui s'écarte. Le catalogue ne doit donc porter ni la fuite ni le tirage du livret.
    $ecarts = [
        'Fellmarak le Roi Sorcier' => [
            'livret' => 'quête 12 : à 0 Body il s\'enfuit par une porte secrète et la quête continue ; '
                .'quête 13 : sa fin dépend d\'un tirage (Zargon\'s Flame)',
            'chez_nous' => 'à 0 Body il MEURT, comme tout boss',
            'raison' => 'René, 2026-10-23 : « Fellmarak pourrait être juste mort sans revenir ». Ces deux fins sont '
                .'propres à l\'arc du livret ; un donjon généré ne rejoue jamais une quête (docs/plan-telor.md).',
        ],
    ];

    foreach ($ecarts as $nom => $ecart) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();

        expect($ecart['raison'])->not->toBeEmpty("{$nom} : écart sans raison écrite")
            ->and($m->phase_suivante)->toBeNull("{$nom} : une seconde forme contredirait « {$ecart['chez_nous']} »")
            ->and((array) $m->capacites)->toBe([], "{$nom} : aucune capacité de fuite ni de tirage ne doit subsister");
    }
});

it('donne à Sir Ragnar `increvable_une_fois`, sans jamais le déclarer `phases`', function () {
    // Sa carte ne change PAS de statistiques : elle ne meurt pas une
    // première fois, point. `phase_suivante` doit donc rester `null`.
    $ragnar = Monstre::where('nom_base', 'Sir Ragnar')->firstOrFail();

    expect($ragnar->phase_suivante)->toBeNull()
        ->and(in_array('increvable_une_fois', $ragnar->capacites, true))->toBeTrue()
        ->and($ragnar->tier)->toBe('boss');
});

it('tire Gretzl ou Gruulob comme boss du thème Jungles of Delthrak — jamais une de leurs FORMES', function () {
    // Vérifie l'intégration au générateur : le pool de rencontre finale du
    // gabarit « Confrontation finale » nomme leurs archétypes, leur `boite` les
    // range dans le thème, et la rotation déterministe de
    // `DemarreurQuete::acheterMonstres()` ne peut tirer que leurs PREMIÈRES
    // phases. Une forme suivante porte le même archétype que sa première phase :
    // sans l'exclusion de `Monstre::nomsDeFormeSuivante()`, Demonape ou Gruulob
    // Forme Démoniaque auraient été des boss du thème comme les autres.
    $this->seed([\Database\Seeders\GabaritQueteSeeder::class]);

    $gabarit = \App\Models\GabaritQuete::where('nom', 'Confrontation finale')->firstOrFail();
    $pool = (array) data_get($gabarit->structure, 'rencontre_finale.archetypes', []);

    expect($pool)->toContain('gretzl_porte_fleau')
        ->and($pool)->toContain('gruulob_sorcier_gobelin');

    foreach (['Gretzl la Porte-Fléau', 'Gruulob, Sorcier Gobelin Corrompu'] as $nom) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();
        expect($m->boite)->toBe('jungles_delthrak', "{$nom} : thème")
            ->and($m->tier)->toBe('boss', "{$nom} : palier");
    }

    // Pest lit chaque argument de `toContain` comme une valeur cherchée : pas de
    // message en second argument.
    expect(Monstre::nomsDeFormeSuivante())
        ->toContain('Demonspider', 'Demonape', 'Gruulob, Forme Démoniaque');

    // Les SEULS boss du thème sont les deux premières phases (§1.3 du plan
    // Delthrak : « actif, mais SANS boss » avant ce chantier) ET, depuis le 2026-10-15, le Scion
    // Fleur-Pourrie — le boss final du livret (quête 14 voie B), nommé en CRÉATURE : sans répertoire
    // de sorcier, il n'a pas d'archétype.
    $bossDuTheme = Monstre::where('tier', 'boss')
        ->where('boite', 'jungles_delthrak')
        ->whereNotIn('nom_base', Monstre::nomsDeFormeSuivante())
        ->orderBy('nom_base')
        ->pluck('nom_base')
        ->all();

    expect($bossDuTheme)->toBe(['Gretzl la Porte-Fléau', 'Gruulob, Sorcier Gobelin Corrompu', 'Scion Fleur-Pourrie']);
    expect(\App\Partie\DemarreurQuete::BOITES_THEMATIQUES)->toContain('jungles_delthrak');
});

it('donne à chaque créature de Jungles le trait que son livret lui prête', function () {
    // Les 4 mots-clés portés (p. 48-49). *Spawn* et la double-action du
    // tacticien restent dehors, faute de mécanique — reference/16 §4.6.
    $traits = [
        // Attaque 0 : il ne frappe pas, il s'accroche (jeton sur la fiche).
        // `venimeux` ajouté le 2026-10-05 (carte « Spawnling », « Venomous.
        // Agile. ») — inerte en pratique (Attaque 0), cité quand même.
        'Rejeton putride' => ['agile', 's_accroche', 'venimeux'],
        'Crâne putride' => ['racines_entravantes'],
        'Raptor' => ['tacticien'],
        'Rampant putride' => ['agile', 'venimeux'],
        'Serpent géant' => ['venimeux'],
        'Singe géant' => ['agile'],
    ];

    foreach ($traits as $nom => $attendus) {
        $capacites = (array) Monstre::where('nom_base', $nom)->firstOrFail()->capacites;

        foreach ($attendus as $trait) {
            expect(in_array($trait, $capacites, true))->toBeTrue("{$nom} devrait porter « {$trait} »");
        }
    }
});

it('route au budget de rencontre, plutôt que d\'interdire le palier, la créature `base` ENDURANTE', function () {
    // Ce qui a fait un anéantissement le 2026-08-10 n'est pas la puissance de
    // frappe : c'est l'ENDURANCE. Le Troll cumulait 3 PV et 4 dés de défense
    // dans un palier où tout le monde avait 1 PV — un barbare lui arrachait
    // 0,98 PV par attaque là où il tuait n'importe quel autre monstre de base
    // d'un coup, pendant que le troll rendait 1,40 PV par coup. Le garde-fou
    // posé ce jour-là était un INTERDIT : aucun monstre `base` à la fois
    // Body ≥ 3 ET Défense ≥ 4.
    //
    // ⚠ PRINCIPE ABANDONNÉ le 2026-10-05 : les cartes officielles donnent
    // exactement ce profil à deux monstres de base SOURCÉS (Guerrier du Chaos
    // 3/4, Gargouille 3/5) — l'interdit contredirait la carte elle-même. La
    // vraie protection n'était jamais le plafond de Body : c'est le `cout`,
    // mesuré par attaques-à-3-dés pour abattre
    // (`docs/regles/bestiaire-et-rencontres.md`), qui route un monstre
    // devenu coûteux vers les « forts » du budget de rencontre
    // (`DemarreurQuete::acheterMonstres()`, seuil `seuil_cout_fort`) —
    // achetés UN SEUL à la fois, jamais mass-achetés dans le tas des
    // « faibles » comme le Troll l'avait été. C'est EXACTEMENT ainsi que
    // l'Assassin (cout 6) est déjà protégé depuis Rise of the Dread Moon.
    $seuil = (int) config('jeu.rencontres.seuil_cout_fort', 3);

    // ⚠ `cout > 0` : une figure à cout NUL n'est jamais achetée ni errante (les figures d'auteur du classique seul, lot E3,
    // 2026-11-28, et la Vrille). Elle ne se route donc vers aucun budget : elle n'entre pas dans cette règle.
    $endurants = Monstre::where('tier', 'base')
        ->where('cout', '>', 0)
        ->where('pv_body', '>=', 3)
        ->where('defense', '>=', 4)
        ->get();

    expect($endurants)->not->toBeEmpty('scénario de test périmé : plus aucun monstre `base` endurant à router');

    foreach ($endurants as $m) {
        expect((int) $m->cout)->toBeGreaterThan($seuil, "{$m->nom_base} : endurant mais pas routé vers les « forts » (cout {$m->cout} <= seuil {$seuil})");
    }

    // …et le coût le plus cher du palier reste sous celui du palier au-dessus
    // (tient encore avec les cartes officielles — Gargouille à 7, Garde-mage/
    // Sorcier du Dread à 8 : à surveiller, pas à figer en dur si une future
    // carte le fait basculer).
    $maxBase = (int) Monstre::where('tier', 'base')->max('cout');
    // `cout > 0` pour la même raison que plus haut : un sous-boss à cout nul n'est jamais acheté, il ne borne pas le palier.
    $minSousBoss = (int) Monstre::where('tier', 'sous_boss')->where('cout', '>', 0)->min('cout');

    expect($maxBase)->toBeLessThan($minSousBoss, 'les paliers se chevauchent en coût');
});

it('donne 2 cases à chaque figure dont le livret dessine un jeton OVALE ou une TUILE de 2 cases, et à elles seules — sauf exception nommée', function () {
    // René, 2026-10-29. Un livret qui dessine des ovales les réserve aux figures de 2 cases : sur la carte de
    // l'Ogre Horde (F9528 PDF 36), chaque ovale d'ogre couvre exactement 2 cases, chaque rond une seule. D'où
    // l'Ogre (Mage of the Mirror) et l'Ogre guerrier ramenés à 1 case (jetons ronds à côté d'ovales, dans la
    // même légende), et le Blightcrawler (Rampant putride, Deathspinner) passé à 2. Le Loup géant est en plus
    // nommé grand monstre par son texte (F7539 PDF 6). Les jetons OVALES sont la liste `ovales` de
    // `config/symboles_monstres.php`, que `SymbolesMonstresTest` confronte aux fichiers et au manifeste.
    $exceptions = [
        // Son livret ne dessine AUCUN ovale (la planche « Design Your Own » le fait seulement plus grand) ;
        // son texte le nomme : « When a monster takes up more than one square (the Frozen Horror in this
        // quest pack, for instance) » (F5815 PDF 6).
        'Horreur des Glaces',
    ];
    $ovales = config('symboles_monstres.ovales');

    foreach ($ovales as $nom) {
        expect(Monstre::where('nom_base', $nom)->firstOrFail()->emprise())->toBe(['l' => 1, 'h' => 2], "{$nom} : jeton ovale");
    }

    // TUILES (2026-10-29) : le livret pose la tuile de la figure ; sa taille DIT l'emprise. Fichier 2:1 = deux cases
    // (le Golem Cœur-de-Forge, F9907 PDF 12 — René : « Oui passe à 2 cases »), fichier carré = une case (le Spawnling).
    // Un fichier CARRÉ de plusieurs cases (le Bloomrot Scion, 4×4, 2026-11-05) se déclare au manifeste (`carre_de_cases`),
    // et sa taille suit : 256 px par case.
    $manifeste = collect(json_decode((string) file_get_contents(base_path('image-tools/symboles-livrets/manifeste.json')), true)['symboles'])->keyBy('cle');
    $tuilesDeDeux = [];
    $tuilesCarrees = [];
    foreach (config('symboles_monstres.tuiles') as $nom) {
        $cle = config('symboles_monstres.cles')[$nom] ?? Illuminate\Support\Str::slug($nom);
        [$largeur, $hauteur] = getimagesize(public_path("images/livrets/monstres/{$cle}.webp"));
        $deux = $largeur === 2 * $hauteur;
        $cotes = $largeur === $hauteur ? (int) ($manifeste[$cle]['carre_de_cases'] ?? 1) : 1;
        expect(Monstre::where('nom_base', $nom)->firstOrFail()->emprise())
            ->toBe(['l' => $deux ? 1 : $cotes, 'h' => $deux ? 2 : $cotes], "{$nom} : tuile {$largeur}×{$hauteur}");
        if ($deux) {
            $tuilesDeDeux[] = $nom;
        }
        if ($cotes > 1) {
            expect($largeur)->toBe(256 * $cotes, "{$nom} : un carré de {$cotes} cases fait 256 px par case");
            $tuilesCarrees[] = $nom;
        }
    }
    expect($tuilesDeDeux)->toContain('Golem Cœur-de-Forge');
    expect($tuilesCarrees)->toContain('Scion Fleur-Pourrie');

    $grandes = Monstre::all()->filter(fn (Monstre $m) => $m->grandeTaille())->pluck('nom_base')->sort()->values()->all();
    $sansOvale = array_values(array_diff($grandes, $ovales, $tuilesDeDeux, $tuilesCarrees));
    sort($exceptions);

    expect($sansOvale)->toBe($exceptions, 'une figure de 2 cases sans jeton ovale ni tuile de 2 cases doit être une exception nommée');

    foreach (['Ogre', 'Ogre guerrier'] as $nom) {
        expect(Monstre::where('nom_base', $nom)->firstOrFail()->grandeTaille())->toBeFalse("{$nom} : jeton rond, une case");
    }
    expect(Monstre::where('nom_base', 'Loup géant')->firstOrFail()->grandeTaille())->toBeTrue();
});

it('déclare `attaque_diagonale` sur l\'Assassin, Abraxus, la Vrille et le Scion Fleur-Pourrie, et nulle part ailleurs', function () {
    // Carte « Assassin » (Rise of the Dread Moon, p15, © 2023, scan de René
    // 2026-10-05) : « Each Assassin may attack diagonally. » Le comportement
    // EN JEU (un Assassin en diagonale attaque, un Gobelin en diagonale non)
    // est testé par `AttaqueDiagonaleMonstreTest` — ce test-ci verrouille
    // seulement le CATALOGUE : la capacité est déclarée au bon endroit et
    // nulle part ailleurs par accident.
    //
    // Deux porteurs de plus depuis le 2026-10-15, chacun sur sa ligne du livret (F9907 p. 39) :
    // « *Tendrils may attack diagonally. » (la Vrille) et « *The Bloomrot Scion has a sweeping
    // attack that targets all heroes adjacent and diagonal to it. » (le Scion — son balayage lit la
    // MÊME adjacence diagonale, `ResolveurTour::heroAuContact()`).
    // Abraxus (First Light, quête 9, PDF 18, « Abraxus wields a crossbow and can attack diagonally ») : le même lecteur.
    $porteurs = Monstre::all()
        ->filter(fn (Monstre $m) => in_array('attaque_diagonale', (array) $m->capacites, true))
        ->pluck('nom_base')
        ->sort()
        ->values()
        ->all();

    expect($porteurs)->toBe(['Abraxus', 'Assassin', 'Scion Fleur-Pourrie', 'Vrille'], '`attaque_diagonale` : porteurs inattendus : '.implode(', ', $porteurs));
});

it('porte les créatures de Kellar\'s Keep et Bellthor telles que leurs livrets les chiffrent, avec leur `cout` mesuré', function () {
    // Stats relues sur le livret (F4543 q. 1, 5, 6, 9, 10 ; F4193 q. 5 p. 17), dans l'ordre de `MonstreSeeder`. Le `cout`
    // suit la méthode du bestiaire (Body / (1,5 − Défense/6), placé sur la droite du palier) — voir le commentaire du seeder.
    $attendus = [
        //  Mv At Df Bd Mi  palier      boîte           cout
        'Squelette-roi nain'    => [6, 3, 4, 2, 0, 'sous_boss', 'kellars_keep', 8],
        'Gargouille-statue'     => [6, 4, 5, 3, 4, 'base',      'kellars_keep', 7],
        'Gargouille gardienne'  => [6, 4, 5, 4, 4, 'boss',      'kellars_keep', 13],
        'Borokk'                => [7, 4, 4, 3, 3, 'sous_boss', 'kellars_keep', 9],
        'Gragor'                => [7, 4, 4, 3, 3, 'sous_boss', 'kellars_keep', 9],
        'Bellthor'              => [6, 4, 6, 3, 3, 'sous_boss', 'witch_lord',  10],
        // Le métamorphe (F4543 p. 25 note A) : la forme de départ, l'Abomination (6/3/3/2/3) ; cout = 8 formes × 2,0 attaques.
        'Métamorphe'            => [6, 3, 3, 2, 3, 'sous_boss', 'kellars_keep', 16],
    ];

    foreach ($attendus as $nom => [$mv, $at, $df, $bd, $mi, $tier, $boite, $cout]) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();

        expect([(int) $m->deplacement, (int) $m->attaque, (int) $m->defense, (int) $m->pv_body, (int) $m->pv_mind,
            $m->tier, $m->boite, (int) $m->cout])
            ->toBe([$mv, $at, $df, $bd, $mi, $tier, $boite, $cout], "{$nom} : stats ou palier ou coût divergents du livret");
    }

    // Les capacités sont celles du livret, et seulement celles-là.
    expect(array_keys((array) Monstre::where('nom_base', 'Squelette-roi nain')->first()->capacites))->toBe(['passif_jusqua'])
        ->and(Monstre::where('nom_base', 'Gargouille-statue')->first()->capacites['passif_jusqua'])
            ->toBe(['declencheur' => 'fouille_de_la_salle', 'intouchable_jusqua' => 'action'])
        ->and(Monstre::where('nom_base', 'Gargouille gardienne')->first()->capacites)->toBe(['immunite_sorts'])
        ->and(Monstre::where('nom_base', 'Borokk')->first()->capacites['attaque_mind'])->toBe(['des' => 2, 'portee' => 'salle_ou_couloir'])
        ->and(Monstre::where('nom_base', 'Bellthor')->first()->capacites['attaque_mind'])
            ->toBe(['des' => 6, 'portee' => 'salle', 'apres_attaque' => true])
        ->and(Monstre::where('nom_base', 'Gragor')->first()->archetype_lanceur)->toBe('gragor_kellar');

    // Le registre des déclencheurs est fermé : chaque valeur portée appartient à la liste déclarée.
    foreach (Monstre::all() as $m) {
        $passif = data_get((array) $m->capacites, 'passif_jusqua');

        if (is_array($passif)) {
            expect(in_array($passif['declencheur'], \App\Engine\MotsClesAdversaires::PASSIF_DECLENCHEURS, true))->toBeTrue($m->nom_base)
                ->and(! isset($passif['intouchable_jusqua']) || in_array($passif['intouchable_jusqua'], \App\Engine\MotsClesAdversaires::PASSIF_INTOUCHABLE_JUSQUA, true))->toBeTrue($m->nom_base);
        }
    }
});


it('porte les créatures de The Crypt of Perpetual Darkness telles que le livret les chiffre (G1798, pages imprimées)', function () {
    // Stats relues sur le TEXTE du livret, chacune à sa page imprimée (chantier EXT-CRYPTE, 2026-10-23). Le Crâne du
    // Dread n'a ni mouvement ni Mind au livret : 0 par défaut, et l'écart est écrit au seeder (`MonstreSeeder`).
    $livrets = [
        'Sorcière des Marais' => [4, 2, 3, 2, 3],          // p. 11, quête 3 note C (« the Dread sorcerer represents a swamp hag »)
        'Squelette de minotaure' => [6, 3, 3, 2, 0],        // p. 13, quête 4 note C
        'Buubhealxea, reine gobeline' => [8, 3, 3, 3, 2],   // p. 15, quête 5 note E
        'Roi Archaloneus' => [6, 4, 4, 4, 3],               // p. 17, quête 6 note B
        'Momie-naine' => [5, 4, 5, 4, 0],                   // p. 21, quête 8 note C
        'Kedrick Gilbane' => [7, 5, 5, 4, 4],               // p. 23, quête 9 note C
        'Venim le Dragon' => [7, 5, 5, 4, 4],               // p. 25, quête 10
        'Crâne du Dread' => [0, 2, 0, 1, 0],                // p. 5 (composants) et p. 23 note A : 2 dés, 1 Body, 0 Défense
    ];

    foreach ($livrets as $nom => $attendu) {
        expect(statsDe($nom))->toBe($attendu, "{$nom} : bloc de stats");
    }
});

it('porte MAGRIAN, le Dread Wraith, EXACTEMENT comme le livret (F6646 p. 33, rendu PNG : 9/6/4/5/5, éthéré, quatre capacités)', function () {
    $magrian = Monstre::where('nom_base', 'Magrian')->firstOrFail();

    expect([$magrian->deplacement, $magrian->attaque, $magrian->defense, $magrian->pv_body, $magrian->pv_mind])
        ->toBe([9, 6, 4, 5, 5])
        ->and($magrian->boite)->toBe('dread_moon')
        ->and($magrian->tier)->toBe('boss')
        ->and($magrian->archetype_lanceur)->toBe('magrian')
        ->and(in_array('ethere', (array) $magrian->capacites, true))->toBeTrue()
        ->and(data_get($magrian->capacites, 'reactions_defense'))
        ->toBe(['terreur', 'consomme_magie', 'reflexion', 'realite_decalee']);
});

it('porte le Deflect de Gruzbella sur ses TROIS phases (F9528 p. 25 : « redirige l\'attaque vers un héros dans ses 10 cases »)', function () {
    foreach (['Gruzbella Hammerhand', 'Gruzbella Déterminée', 'Gruzbella Imprudente'] as $nom) {
        expect(in_array('redirige_attaque', (array) data_get(Monstre::where('nom_base', $nom)->firstOrFail()->capacites, 'reactions_defense', []), true))
            ->toBeTrue("{$nom} : le Deflect manque.");
    }
});

it('porte les méchants du JEU DE BASE tels que le livret de quêtes F2847 les chiffre, avec leur `cout` mesuré (2026-10-31)', function () {
    // [déplacement, attaque, défense, body, mind, tier, boîte, cout] — stats relues page par page (LQ entre parenthèses).
    $attendus = [
        'Ulag' => [10, 4, 5, 2, 3, 'sous_boss', 'base', 8],                               // quête 3, PDF 5 (LQ p. 9)
        'Grak' => [8, 4, 4, 3, 3, 'sous_boss', 'base', 8],                                // quête 6, PDF 8 (LQ p. 15)
        'Balur' => [8, 2, 5, 3, 7, 'sous_boss', 'base', 9],                               // quête 8, PDF 10 (LQ p. 19)
        'Seigneur Sorcier de Barak Tor' => [10, 5, 6, 4, 6, 'boss', 'base', 14],          // quête 14, PDF 16 (LQ p. 31)
    ];

    foreach ($attendus as $nom => [$mv, $at, $df, $bd, $mi, $tier, $boite, $cout]) {
        $m = Monstre::where('nom_base', $nom)->firstOrFail();

        expect([$m->deplacement, $m->attaque, $m->defense, $m->pv_body, $m->pv_mind, $m->tier, $m->boite, (int) $m->cout])
            ->toBe([$mv, $at, $df, $bd, $mi, $tier, $boite, $cout], "{$nom} : stats, palier ou coût divergents du livret");
    }
});

it('déclare ses ÉCARTS DE COMPORTEMENT du jeu de base, avec leur raison (2026-10-31)', function () {
    // Une divergence de STAT se déclare dans le tableau de `déclare ses DIVERGENCES` ; ici la fiche est exacte, c'est le
    // COMPORTEMENT qui s'écarte. Chaque écart est lu sur le catalogue : rien ne doit le démentir en silence.
    $ecarts = [
        'Seigneur Sorcier de Barak Tor' => [
            'livret' => '« not affected by any weapon or spell other than the Spirit Blade »',
            'chez_nous' => 'aucune immunité : les armes et les sorts le blessent',
            'raison' => 'René, 2026-10-31 : nos quêtes sont générées ; un groupe sans la Lame des Esprits ne pourrait jamais '
                .'le vaincre. Il ne fuit pas (le livret ne lui donne aucune Fuite).',
        ],
    ];
    // Grak n'écarte PLUS rien : « one per turn » et « une fois par quête » sont lus par `sorts_uniques` (2026-10-31).

    foreach ($ecarts as $nom => $ecart) {
        expect($ecart['raison'])->not->toBeEmpty("{$nom} : écart sans raison écrite");
    }

    // Barak Tor : aucune immunité (l'écart nommé ci-dessus), et « fear twice » LEVÉ : Frayeur se compte deux fois.
    $witch = Monstre::where('nom_base', 'Seigneur Sorcier de Barak Tor')->firstOrFail();
    expect($witch->immunitesSorts())->toMatchArray(['totale' => false, 'sauf' => null, 'elements' => null, 'sources' => null])
        ->and((array) $witch->capacites)->toBe(['sorts_uniques' => ['Frayeur' => 2]]);

    $grak = Monstre::where('nom_base', 'Grak')->firstOrFail();
    expect((array) $grak->capacites)->toBe(['sorts_uniques'])
        ->and((array) $grak->capacites)->not->toHaveKey('repertoire_complet');
});

it('range TOUTE créature dans une boîte qui l\'imprime : plus aucun monstre sans boîte (René, 2026-11-06)', function () {
    // Les trois archers étaient les derniers `boite: null` (Q6, 2026-10-02). Un monstre sans boîte passe tous les
    // filtres : il apparaîtrait dans une campagne « jeu de base seul » comme dans une campagne filtrée sur une boîte
    // qui ne le contient pas. Le jeu de base porte ses propres paliers (Ulag, Grak, Balur, Seigneur Sorcier).
    expect(Monstre::whereNull('boite')->pluck('nom_base')->all())->toBe([])
        ->and(Monstre::where('boite', 'base')->where('tier', 'sous_boss')->exists())->toBeTrue()
        ->and(Monstre::where('boite', 'base')->where('tier', 'boss')->exists())->toBeTrue();
});
