<?php

declare(strict_types=1);

use App\Models\Objet;
use Database\Seeders\ObjetSeeder;

/**
 * « Les cartes sont la source » — vérifié, pas déclaré.
 *
 * `config/cartes.php` recense les 61 cartes des deux paquets (armurerie et
 * artefacts). Ce fichier le confronte au catalogue DANS LES DEUX SENS :
 *
 *  1. toute carte marquée portée existe en base ;
 *  2. aucune arme, armure ou artefact du catalogue n'existe sans carte ;
 *  3. une carte non portée dit ce qui lui manque, et n'est PAS en base.
 *
 * Sans ce test, la phrase « le catalogue vient des cartes » resterait une
 * affirmation de documentation — exactement le genre de promesse que ce projet
 * a déjà dû retirer trois fois (`attaque_second_rang`, `ligne_de_vue`, le
 * `jetable` décoratif de la dague).
 */
beforeEach(function () {
    $this->seed([ObjetSeeder::class]);
});

/**
 * Toutes les cartes des deux paquets, à plat.
 *
 * @return list<array<string, mixed>>
 */
function toutesLesCartes(): array
{
    return array_merge(
        (array) config('cartes.equipement.cartes'),
        (array) config('cartes.potions.cartes'),
        (array) config('cartes.artefacts.cartes'),
    );
}

it('recense exactement les trois sources, sans doublon de carte', function () {
    // Le paquet fan Sjeng (27 cartes) a cédé la place aux photos du matériel
    // officiel. ⚠ Les ARTEFACTS ont suivi le 2026-09-03 : les 59 cartes de René
    // remplacent la conversion Ye Olde Inn — 34 artefacts distincts, plus
    // l'Anneau de Feu que Kellar's Keep source ailleurs (doc 18 §3) et qui reste
    // recensé ici, d'où 35.
    expect((array) config('cartes.equipement.cartes'))->toHaveCount(20)
        // 15 + les 3 potions vendues de Wizards of Morcar (« Boutique de
        // l'Alchimiste », lot F, 2026-10-06) : SOURCE DIFFÉRENTE (doc 18 §3,
        // pas potions.pdf), même patron que le Fire Ring côté artefacts.
        // +3 potions de la boutique de l'Alchimiste de Jungles of Delthrak (livret
        // F9907 p. 2, 2026-10-09) : *Potion of Healing* existait déjà (500 po).
        // +1 le 2026-11-23 : la Potion de vitesse elfique (F7539 p. 2), seconde « Potion of Speed » distincte de la 2021.
        ->and((array) config('cartes.potions.cartes'))->toHaveCount(23)
        // +1 de Mage of the Mirror (F7539 p. 14, 2026-10-16) : la Wolfsbane Potion, remède de la
        // malédiction du loup-garou — carte transcrite, aucun prix imprimé.
        // 35 + le Cor des Hearthkin (First Light, lot C, 2026-09-30) + les
        // deux armes en os d'Against the Ogre Horde (lot B, 2026-10-02) + 2
        // de Wizards of Morcar (Drakehide Cuirass, Urdyn the Unmaker, lot
        // 1b, 2026-10-06) : SOURCE DIFFÉRENTE à chaque fois (livret de
        // quêtes, pas une carte des 59 photos), mais fonctionnellement des
        // artefacts — même section que le Fire Ring.
        // +7 de Jungles of Delthrak (livret F9907 p. 50, 2026-10-09) : les six
        // artefacts et l'Ancient Dwarven Relic, aucune clause écartée.
        // +3 de The Crypt of Perpetual Darkness (G1798, chantier EXT-CRYPTE, 2026-10-23) : la Lance du Dragon et
        // la Couronne des Ténèbres (texte du livret p. 4), et la Souris familière (quête 2 note B) — SOURCE LIVRET.
        // +1 de Prophecy of Telor (G0052 p. 10, chantier RESTES-TALISMAN, 2026-10-29) : le Talisman du Savoir maudit,
        // la même carte que le Talisman of Lore, avec les règles de son porteur — source LIVRET, ligne distincte.
        ->and((array) config('cartes.artefacts.cartes'))->toHaveCount(51)
        // Les parchemins DÉRIVENT d'un sort et n'ont pas de ligne `objets` :
        // ils vivent dans leur propre section, hors des contrôles qui suivent.
        ->and((array) config('cartes.parchemins.cartes'))->toHaveCount(19);

    $noms = array_column(toutesLesCartes(), 'carte');
    expect(array_values(array_diff_assoc($noms, array_unique($noms))))
        ->toBe([], 'carte(s) recensée(s) deux fois');
});

it('fait exister en base chaque carte déclarée PORTÉE', function () {
    $manquants = [];

    foreach (toutesLesCartes() as $carte) {
        if (! isset($carte['objet'])) {
            continue;
        }

        if (! Objet::where('nom', $carte['objet'])->exists()) {
            $manquants[] = "{$carte['carte']} → {$carte['objet']}";
        }
    }

    expect($manquants)->toBe([], 'carte(s) déclarée(s) portée(s) mais absente(s) du catalogue : '
        .implode(', ', $manquants).' — sème l\'objet, ou retire `objet` de la carte.');
});

it('n\'admet aucune arme, armure ou artefact SANS carte source', function () {
    // Une seule exception reste, et elle est documentée (doc 01 §8) : la fiole
    // de soin est une carte du deck de TRÉSOR, pas d'armurerie. La trousse à
    // outils a QUITTÉ cette liste — elle a désormais sa carte officielle
    // (Tool Kit, 250 po), là où elle n'était attestée que par le livret.
    // ⚠ Potion d'alchimie / Potion de charme (Wizards of Morcar, doc 18 §8,
    // lot F, 2026-10-06) rejoignent la Fiole de soin pour la MÊME raison :
    // des cartes de TRÉSOR sans prix de boutique, `rarete: unique` pour les
    // exclure du marché, mais aucune ligne `config/cartes.php` — ce ne sont
    // pas des cartes d'armurerie.
    // Lot E4 (2026-11-28), trois pièces de LIVRET sans carte d'armurerie, nommées ici et dans le contrat : la Cotte de mailles
    // elfique (*Mage of the Mirror* p. 8, récompense : « magical elven chain mail armor » — aucune carte ne la porte), le Tome du
    // sorcier (*Prophecy of Telor* p. 6) et l'Huile d'immunité à l'acide (*Crypt of Perpetual Darkness* p. 13). Leur texte donne
    // la valeur : elles ne sont pas inventées, mais elles n'ont pas de carte à confronter.
    $horsPaquets = ['Fiole de soin', "Potion d'alchimie", 'Potion de charme',
        'Cotte de mailles elfique', 'Tome du sorcier', "Huile d'immunité à l'acide"];

    // Les consommables `unique` du paquet d'artefacts comptent aussi.

    $portes = array_values(array_filter(array_column(toutesLesCartes(), 'objet')));

    $catalogue = Objet::whereIn('categorie', ['arme', 'armure', 'outil'])
        ->orWhere(fn ($q) => $q->where('categorie', 'consommable')->where('rarete', 'unique'))
        ->pluck('nom')
        ->all();

    $orphelins = array_values(array_diff($catalogue, $portes, $horsPaquets));

    expect($orphelins)->toBe([], 'objet(s) du catalogue sans carte source : '.implode(', ', $orphelins)
        .' — ajoute la carte à config/cartes.php, ou retire l\'objet du seeder.');
});

it('garde hors du catalogue les cartes NON portées, et dit ce qui leur manque', function () {
    $intrus = [];
    $sansRaison = [];

    foreach (toutesLesCartes() as $carte) {
        if (isset($carte['objet'])) {
            continue;
        }

        // Une carte écartée doit dire POURQUOI : une dette nommée se retrouve,
        // un oubli silencieux jamais.
        if (empty($carte['manque']) || empty($carte['texte']) || empty($carte['nom'])) {
            $sansRaison[] = $carte['carte'];
        }

        // …et elle ne doit surtout pas se retrouver semée à moitié.
        if (! empty($carte['nom']) && Objet::where('nom', $carte['nom'])->exists()) {
            $intrus[] = $carte['nom'];
        }
    }

    expect($sansRaison)->toBe([], 'carte(s) non portée(s) sans nom, texte ou mécanique manquante : '
        .implode(', ', $sansRaison))
        ->and($intrus)->toBe([], 'carte(s) déclarée(s) non portée(s) mais présente(s) en base : '
            .implode(', ', $intrus).' — déclare `objet` sur la carte.');
});

it('porte les 26 cartes d\'armurerie et 9 artefacts annoncés', function () {
    // Le décompte est cité dans reference/16 §2.2 et §9.1, dans le README et
    // dans CLAUDE.md : s'il bouge sans qu'on le veuille, trois documents
    // deviennent faux d'un coup.
    $portees = fn (string $paquet) => count(array_filter(
        (array) config("cartes.{$paquet}.cartes"),
        fn ($c) => isset($c['objet']),
    ));

    // ⚠ Un parchemin ne porte pas d'`objet` : il DÉRIVE d'un sort, donc son
    // marqueur est `sort`. Le compteur ci-dessus le manquait entièrement —
    // porter un parchemin ne faisait bouger aucun chiffre, et rien n'aurait
    // signalé qu'on en retire un.
    $portesSort = fn (string $paquet) => count(array_filter(
        (array) config("cartes.{$paquet}.cartes"),
        fn ($c) => isset($c['sort']),
    ));

    expect($portees('equipement'))->toBe(20)
        // 15 + les 3 potions de « Boutique de l'Alchimiste » (Wizards of
        // Morcar, lot F, 2026-10-06) : immunité au feu réutilisée, second
        // sort du tour réutilisé, annulation de sort nouvelle — les trois
        // sans mécanique manquante.
        ->and($portees('potions'))->toBe(23)
        // 51 artefacts portés sur 51 : le Brassard de Glace (Armband of Ice) est porté depuis le
        // 2026-11-12 — ses quatre clauses ont chacune leur lecteur (`BrassardDeGlaceTest`).
        // ⚠ Trois de plus le 2026-09-03 — Poudre d'Invisibilité, Cape des
        // Ombres, Sceptre de Télékinésie : elles n'ont demandé AUCUNE mécanique
        // neuve, seulement de réunir sur un OBJET ce qui existait sur des sorts.
        // ⚠ Sept de plus le 2026-09-04 — Serre du Corbeau, Bottes de Lièvre,
        // Bottes elfiques, Anneau du Retour, Bouclier de l'Aube, Bâton Ancien,
        // Baguette d'Os : chacune attendait une mécanique, aucune un arbitrage.
        // ⚠ Trois de plus le 2026-09-10 — Orbe Céleste (absorption à jetons
        // sur `infligerMindAHeros()`, Gel de l'Esprit ayant entre-temps rejoint
        // le catalogue côté Dread), Anneau de Chaleur et Raquettes de Vitesse
        // (deux dettes du 2026-09-06 dont la raison avait déjà changé le jour
        // même où elles ont été écrites — `docs/regles/artefacts.md`).
        // ⚠ Une de plus le 2026-09-30 (lot First Light C) : le Cor des
        // Hearthkin, sourcé par le livret de quêtes et non par les 59 photos.
        // ⚠ Deux de plus le 2026-10-02 (lot B, Against the Ogre Horde) : la
        // hache de bataille et l'épée longue en os, mêmes raisons.
        // ⚠ Une de plus le 2026-10-06 (lot 1b, Wizards of Morcar) : la
        // Cuirasse de Peau de Dragon (Drakehide Cuirass) — déplacement fixe
        // nouveau, reste porté sur ses 4 clauses. ⚠ Une de plus le
        // 2026-10-08 (vague 2B) : Urdyn le Défaiseur — `des_attaque_contre`
        // (Lame des Esprits) nomme Golem et Dreadshifter, maintenant au
        // catalogue : aucune mécanique neuve.
        // ⚠ Sept de plus le 2026-10-09 (Jungles of Delthrak, chantier A) : les six
        // artefacts et le trésor-valeur de la p. 50, chacun lu par un mot-clé.
        // ⚠ Trois de plus le 2026-10-23 (The Crypt of Perpetual Darkness) : la Lance du Dragon, la Couronne des
        // Ténèbres (sa clause « voir dans le noir » ÉCARTÉE, `docs/regles/artefacts.md`) et la Souris familière.
        // ⚠ Un de plus le 2026-10-29 (Prophecy of Telor, Talisman du Savoir maudit, portée malédiction comprise).
        // ⚠ Un de plus le 2026-11-12 (The Frozen Horror, Brassard de Glace) : la dernière carte de glace écartée à cette date.
        ->and($portees('artefacts'))->toBe(51)
        // 19 parchemins sur 19 (18 avant le lot 4 de Ice Bridge, 2026-11-13) : 11 désignaient un sort que nous avions déjà,
        // trois ont été écrits le 2026-09-04 — Trésor sans Péril, Récupération
        // Psychique, Éclair — et *Warmth* a rejoint la liste le 2026-09-06
        // (phase 5, examen carte par carte de la boîte GLACE) : un soin fixe
        // de 3, sans zone ni résistance ni terrain, rien ne lui manquait que
        // l'examen. Patinage (Skate) rejoint la liste le 2026-11-12 (`bonus_deplacement`,
        // `franchit_figures`, `ce_tour`). Chill (Morsure du Froid, zone de contact) rejoint la liste le
        // 2026-11-13 (`zone`, `cible: monstres_zone`, `degats_fixes`). Ice Storm (Tempête de Glace, zone de carré
        // 2×2 au choix du joueur) le rejoint le même jour (lot 3), Ice Bridge (Pont de Glace, pose de terrain) au lot 4 :
        // plus aucune carte de parchemin écartée.
        ->and($portesSort('parchemins'))->toBe(19);
});
