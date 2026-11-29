<?php

namespace Database\Seeders;

use App\Engine\RareteButin;
use App\Models\Objet;
use App\Models\Sort;
use Illuminate\Database\Seeder;

/**
 * Catalogue Market (doc 04 §4) + consommables du doc 01 §8 + un parchemin par sort (doc 02 §6).
 *
 * **Armes, armures, matériel et potions sont les 35 CARTES OFFICIELLES
 * Hasbro**, photographiées par René et transcrites carte par carte en
 * `reference/16_armurerie.md` §2.1bis — 20 d'équipement (`equipments.pdf`),
 * 15 de potions (`potions.pdf`), chacune tamponnée © 2021, 2022 ou 2023.
 *
 * Elles ont REMPLACÉ (2026-08-15) la conversion fan de Ye Olde Inn qui servait
 * jusque-là de source, et dont l'auteur écrit lui-même « I have changed some
 * item costs and functionality » : douze armes et armures qu'aucune carte
 * n'atteste ont été supprimées (migration `paquet_officiel_hasbro`), dix pièces
 * retarifées, et le Bâton est revenu de 2 dés à 1. Ce qui reste hors paquet est
 * nommément justifié : les potions du DECK DE TRÉSOR du plateau, que
 * `DeckFouille` tire par leur nom, et la trousse à outils (livret, LR p. 19).
 *
 * Les clés d'`effet` employées ici forment un vocabulaire fermé
 * (`App\Engine\MotsClesEquipement`, référence `reference/19_mots_cles_effets.md`
 * §9) : toute clé nouvelle doit y être déclarée, sans quoi
 * `ObjetsFonctionnelsTest` casse.
 *
 * Choix faits où les docs sont muets :
 * - prix des potions (« variable » dans le doc) : valeurs de départ à équilibrer ;
 * - parchemins : rareté dérivée de la difficulté du sort (1 → commun, 2 → peu_commun, 3 → rare) ;
 *   HORS MARCHÉ depuis le 2026-10-16 (René) : on ne les achète ni ne les revend, on les
 *   trouve au mobilier (bibliothèque, établi d'alchimiste) ou en épreuve. C'est la
 *   CATÉGORIE `parchemin` qui les retire de l'étal (`PhaseMarche::estHorsMarche()`),
 *   donc aucun drapeau à poser ligne à ligne. Leur `prix_base` ne sert plus à aucune
 *   transaction : il n'est pas sourcé (100/200/350 = barème de projet, non trouvé dans
 *   les livrets) et reste seulement parce que le guide l'affiche ; la colonne reste.
 * - la trousse à outils ne vient pas de ce paquet (il n'a que des armes et des
 *   armures) mais du livret officiel, LR p. 19.
 */
class ObjetSeeder extends Seeder
{
    public function run(): void
    {
        // Épée longue et Hache de bataille sont extraites en VARIABLES (et non
        // laissées comme simples lignes du tableau ci-dessous) : les armes EN
        // OS d'Against the Ogre Horde (p. 8, plus bas) en sont DÉRIVÉES — même
        // `effet`/`tag_equipement`/`des_attaque`, jamais retapés une seconde
        // fois. C'est la même discipline que les variantes à distance du
        // bestiaire (`MonstreSeeder`) : un déclin de la base, lu une fois.
        $epeeLongue = ['nom' => 'Épée longue', 'categorie' => 'arme', 'metallique' => true, 'prix_base' => 350, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
            'effet' => ['des_attaque' => 3, 'attaque_diagonale' => true]];
        $hacheDeBataille = ['nom' => 'Hache de bataille', 'categorie' => 'arme', 'metallique' => true, 'prix_base' => 450, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_deux_mains',
            'effet' => ['des_attaque' => 4, 'deux_mains' => true]];

        /**
         * Arme EN OS (lot B, Against the Ogre Horde p. 8, verbatim) : « Weapons
         * made of bone are identical to weapons of the same name found in the
         * armory, but bone weapons have no gold coin value and cannot be
         * bought or sold. » Le livret en nomme deux : la hache de bataille en
         * os (table de trésor du tournoi, p. 13) et l'épée longue en os
         * (quête 4, note C).
         *
         * DÉRIVÉE de l'arme ordinaire : `effet` et `tag_equipement` COPIÉS du
         * même tableau php que l'arme de base (jamais retapés), seuls `nom`,
         * `prix_base` (0, « no gold coin value »), `rarete` et `metallique`
         * changent. Le lien est déclaré par `os_de` (le `nom` de l'arme de
         * base), lu par aucun code de RÉSOLUTION — nul besoin, puisque
         * `effet`/`tag_equipement` sont déjà identiques en base — seulement
         * par les tests et par `GuideController` (provenance affichée).
         *
         * ⚠ `metallique: false` — l'os n'est PAS un métal (`docs/regles/
         * equipement-et-armurerie.md`) : la Rouille (carte de Dread) ne le
         * rouille pas, et un Druide/Rogue/Barde qui raisonne sur `metallique`
         * traite la copie en os comme SA PROPRE pièce, pas comme l'originale.
         *
         * ⚠ `rarete: 'unique'` plutôt qu'une clé neuve « invendable » :
         * « cannot be bought or sold » EST déjà la règle d'un artefact chez
         * nous — `PhaseMarche::ouvrir()` exclut `rarete = 'unique'` de l'étal
         * (jamais achetable), et `PhaseMarche::REFUS_VENTE_UNIQUE` refuse déjà
         * sa revente (jamais vendable), la Forge s'y refuse déjà aussi
         * (`Forge::ameliorer()`/`retirer()`). Inventer un second mécanisme qui
         * ferait la même chose serait la clé décorative que ce projet évite :
         * on réutilise le lecteur existant plutôt que d'en écrire un autre.
         * Conséquence choisie et assumée : une arme en os devient un
         * CANDIDAT du coffre à artefact de fin de donjon
         * (`DeckFouille::choisirArtefact()`, filtré `boite: 'horde_ogre'`
         * comme les Raquettes de Vitesse le sont à `horreur_des_glaces`) —
         * c'est le seul endroit du jeu procédural où elle peut apparaître,
         * faute d'étal de marchand ou de table de butin de mobilier à qui la
         * confier (voir le commentaire au fil du texte, plus bas).
         */
        $armeEnOs = function (array $base, string $nomOs): array {
            return [
                'nom' => $nomOs,
                'categorie' => 'arme',
                'metallique' => false,
                'rarete' => 'unique',
                'prix_base' => 0,
                'emplacement' => $base['emplacement'],
                'tag_equipement' => $base['tag_equipement'],
                'boite' => 'horde_ogre',
                'os_de' => $base['nom'],
                'effet' => $base['effet'],
            ];
        };

        $hacheDeBatailleEnOs = $armeEnOs($hacheDeBataille, 'Hache de bataille en os');
        $epeeLongueEnOs = $armeEnOs($epeeLongue, 'Épée longue en os');

        $objets = [
            // ----- Armes : les 10 cartes officielles, par prix croissant -----
            //
            // Source : `equipments.pdf`, photos du paquet réel (© 2021/2022/2023
            // Hasbro), transcrit carte par carte en `reference/16_armurerie.md`
            // §2.1bis. C'est ce paquet-ci qui fait foi, et non plus la
            // conversion fan de §2.2, dont l'auteur écrit lui-même avoir changé
            // « some item costs and functionality ».
            //
            // Les RESTRICTIONS DE CLASSE des cartes passent par `tag_equipement`
            // × `classes_heros.tags_equipement` — jamais par une clé d'effet :
            //   sans mention          → `arme_legere`   (toutes les classes)
            //   « not the wizard »    → `arme_courante` / `arme_distance`
            //                           / `arme_deux_mains`
            //   « only the warlock »  → `arme_warlock`
            // `deux_mains` reste ORTHOGONAL au tag : il ne dit rien de la classe,
            // seulement qu'aucun bouclier ne l'accompagne.
            // ⚠ `metallique` est la MATIÈRE de la pièce, et depuis le 2026-09-04
            // elle ne décrit plus seulement les armures : la carte de Dread
            // *Rust* (« any one metal sword or helmet ») a besoin de savoir
            // qu'une épée est en métal. La règle de marquage est simple et
            // vérifiable : on marque une pièce quand un LECTEUR peut agir sur ce
            // fait. Armures → les trois lecteurs de classe (Barde, Druide,
            // Rogue) ; armes → la Rouille, et elle seule.
            //
            // Restent donc NON marqués, chacun pour sa raison :
            //  - le **Bouclier**, décision documentée : les cartes le nomment
            //    séparément du métal, et le marquer retirerait au Druide un
            //    bouclier qu'elles lui laissent ;
            //  - le **Bâton**, la **Baguette** et l'**Arbalète**, qui sont de
            //    bois — c'est aussi ce qui les rend immunisés à la Rouille sans
            //    qu'on ait à l'écrire nulle part ;
            //  - les **artefacts en métal**, parce que la Rouille est « not
            //    effective against artifacts » et qu'aucun autre lecteur ne
            //    regarde la matière d'une ARME : ce serait un fait que rien ne
            //    pourrait jamais lire.
            ['nom' => 'Dague', 'categorie' => 'arme', 'metallique' => true, 'prix_base' => 25, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_legere',
                // « A dagger can also be thrown at any monster you can see but
                // is lost once it is thrown. » La perte, que nous appliquions
                // sans source, est ÉCRITE sur la carte officielle.
                'effet' => ['des_attaque' => 1, 'jetable' => true]],
            // Le bâton retombe à 1 dé : c'est le chiffre de sa carte. Il gagne
            // la diagonale (« Because of its length ») et interdit le bouclier
            // (« You may not use a shield when using this weapon »), ce que
            // `deux_mains` exprime chez nous. Aucune restriction de classe.
            ['nom' => 'Bâton', 'categorie' => 'arme', 'prix_base' => 100, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_legere',
                'effet' => ['des_attaque' => 1, 'attaque_diagonale' => true, 'deux_mains' => true]],
            // Baguette du Warlock : « It may only be used by the warlock » —
            // d'où son tag propre, et non plus `armure_magicien`, qui l'ouvrait
            // au magicien contre le texte de la carte. ⚠ Pas
            // `inutilisable_adjacent` : rien ne l'interdit au contact,
            // contrairement à l'arbalète.
            ['nom' => 'Baguette', 'categorie' => 'arme', 'prix_base' => 125, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_warlock',
                'effet' => ['des_attaque' => 2, 'portee' => 'distance']],
            ['nom' => 'Épée courte', 'categorie' => 'arme', 'metallique' => true, 'prix_base' => 150, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
                'effet' => ['des_attaque' => 2]],
            // La Hachette EXISTE au matériel officiel (© 2023) : doc 16 §2.1 et
            // un commentaire de GroupeController soutenaient le contraire.
            ['nom' => 'Hachette', 'categorie' => 'arme', 'metallique' => true, 'prix_base' => 200, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
                'effet' => ['des_attaque' => 2, 'jetable' => true]],
            ['nom' => 'Rapière', 'categorie' => 'arme', 'metallique' => true, 'prix_base' => 250, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
                'effet' => ['des_attaque' => 2, 'attaque_diagonale' => true]],
            // Broadsword : 3 dés, PAS de diagonale — le diagramme des armes
            // longues du livret officiel (p. 14) lui oppose justement le bâton.
            ['nom' => 'Épée large', 'categorie' => 'arme', 'metallique' => true, 'prix_base' => 250, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
                'effet' => ['des_attaque' => 3, 'attaque_diagonale' => false]],
            // Longsword : l'une des deux seules armes que le livret OFFICIEL
            // nomme comme frappant en diagonale (« like the staff and the
            // longsword », p. 14). Une main : elle se combine au bouclier.
            $epeeLongue,
            ['nom' => 'Arbalète', 'categorie' => 'arme', 'prix_base' => 350, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_distance',
                // « You may fire at any monster that you can see. However, you
                // cannot fire at a monster that is adjacent to you. » — les deux
                // moitiés de `portee: distance` + `inutilisable_adjacent`, cette
                // fois SOURCÉES sur le matériel officiel.
                'effet' => ['des_attaque' => 3, 'portee' => 'distance', 'inutilisable_adjacent' => true]],
            // La hache de bataille N'EST PAS une arme longue : sa carte dit
            // seulement « You may not use a shield when using this weapon ».
            $hacheDeBataille,

            // ----- Matériel : les 4 cartes qui ne sont ni arme ni armure -----
            //
            // `categorie: outil` + `emplacement: consommable`, et c'est délibéré
            // sur les trois tableaux : ils s'empilent, ils sortent de la
            // capacité de sac, et `MoteurPotions::boire()` les REFUSE déjà (sa
            // garde d'entrée teste la catégorie) — la manette ne proposera donc
            // jamais « Boire » sur une bombe fumigène.
            ['nom' => 'Chausse-trappes', 'categorie' => 'outil', 'prix_base' => 100, 'emplacement' => 'consommable',
                'effet' => ['pose_chausse_trappes' => true]],
            ['nom' => 'Bombe fumigène', 'categorie' => 'outil', 'prix_base' => 100, 'emplacement' => 'consommable',
                'effet' => ['enfume_monstre_adjacent' => true]],
            // « Counts as a Tool Kit for disarming traps and you are always
            // considered to be armed with a dagger. It can only be used by the
            // Rogue. » ⚠ Elle n'ajoute AUCUN dé — le Rogue à mains nues en
            // lance déjà un, autant que la dague : ce qu'elle donne, ce sont les
            // règles qui EXIGENT une dague (son Ambidextrie).
            ['nom' => 'Bandoulière', 'categorie' => 'outil', 'prix_base' => 300, 'emplacement' => 'sac', 'tag_equipement' => 'outil_rogue',
                'effet' => ['permet_desamorcage' => true, 'compte_comme_arme' => 'Dague']],
            // « It kills any undead creature (skeleton, zombie, or mummy). »
            // Les trois noms sont des `monstres.nom_base`, comme sur la Lame des
            // Esprits — aucun tag « mort-vivant » n'est inventé sur le bestiaire.
            // + le Crâne putride (2026-11-27) : « Skullblight […] They can be destroyed by Holy Water » (Jungles of
            // Delthrak, F9907 p. 49) — partout, RPG compris (René), migration 2026_11_27_120000.
            ['nom' => 'Eau bénite', 'categorie' => 'outil', 'prix_base' => 400, 'emplacement' => 'consommable',
                'effet' => ['tue_creatures' => ['Squelette', 'Zombie', 'Momie', 'Crâne putride']]],
            // COR DES HEARTHKIN (First Light, FL-Q p. 6, lot C 2026-09-30) :
            // « each hero places a Hearthkin Skeleton on a square within
            // their room or corridor […] the horn crumbles to dust ». Même
            // famille que l'Eau bénite/les Chausse-trappes juste au-dessus :
            // un `outil` CONSOMMABLE, perdu à l'usage.
            // ⚠ `prix_base: 0` est délibéré, PAS une supposition : ce n'est
            // pas une carte d'équipement avec un prix imprimé, c'est un effet
            // du livret de QUÊTE — rien à sourcer. L'objet est de surcroît
            // `rarete: unique` : jamais acheté, jamais vendu
            // (`PhaseMarche::REFUS_VENTE_UNIQUE`), donc ce chiffre ne nourrit
            // jamais une transaction réelle.
            ['nom' => 'Cor des Hearthkin', 'categorie' => 'outil', 'rarete' => 'unique', 'prix_base' => 0,
                'emplacement' => 'consommable',
                'effet' => ['invoque_squelettes_hearthkin' => true]],

            // ⚠ CIBLE ADJACENTE (René, 2026-09-11, en jouant) : « lorsqu'on
            // utilise une potion, il faudrait pouvoir cibler le joueur actuel
            // OU un joueur adjacent ». Toutes les potions ci-dessous — sauf
            // l'Élixir de Vie et la Poudre d'Invisibilité, DÉJÀ en `heros`
            // (activables, un tiers en était déjà la cible normale) — portent
            // donc `cible: heros_adjacent` : le porteur ou un voisin
            // orthogonal (`MotsClesSort::CIBLE_HEROS_ADJACENT`).
            //
            // RAISON de l'ouverture à TOUTES : chaque effet ci-dessous s'écrit
            // sur la ligne / les conditions du BUVEUR (`MoteurPotions::boire()`)
            // et n'est jamais relu au nom de « qui agit en ce moment » — un
            // soin, une condition (`duree`), un compteur `capacites_tour`, un
            // total de sorts restaurés appartiennent tous au buveur et sont
            // relus à SON prochain jet/attaque/défense/déplacement, qu'il
            // s'agisse de son propre tour ou d'un tour ultérieur dans la même
            // manche. Le seul chemin « en direct » (`deplacement_multiplie`
            // appliqué immédiatement à `deplacement_restant`) ne s'applique
            // de toute façon QUE si le buveur est déjà en train de bouger —
            // vrai pour soi-même bue avant de partir aussi bien que pour un
            // voisin : aucune potion de la liste n'a de mécanique qui exige
            // d'être son propre porteur. Rien n'empêche donc de la tendre.
            //
            // Fiole trouvée en fouille : soin ALÉATOIRE (1d6), là où la potion
            // achetée au marché rend un montant fixe. Rareté `unique` pour la
            // tenir hors de l'étal — on ne l'achète pas, on la trouve.
            ['nom' => 'Fiole de soin', 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 100, 'emplacement' => 'consommable',
                'effet' => ['soin_pv_body_de' => 6, 'cible' => 'heros_adjacent']],

            // Potions du deck de trésor du plateau. Elles réutilisent les clés
            // que le moteur lit déjà (`bonus_des_attaque`/`bonus_des_defense`,
            // `duree`, `condition_appliquee`) — aucune mécanique nouvelle.
            // Deux attaques dans le même tour (et non des dés en plus) :
            // l'attaque vient de l'arme chez nous, un bonus de dés n'aurait pas
            // rendu la carte du plateau.
            // SOURCE — « Heroic Brew », carte de trésor de BASE (© 2021) et de First
            // Light (© 2024), reference/16 §7.4. ⚠ PRIX 150 NON SOURCÉ : la carte
            // n'en porte pas. Carte de trésor SANS PRIX → `hors_marche` (René,
            // 2026-10-16 : « On ne peut pas vendre les potions qu'on trouve dans
            // les trésors ») : ni à l'étal, ni revendable ; trouvable et buvable.
            ['nom' => "Potion d'héroïsme", 'categorie' => 'consommable', 'prix_base' => 150, 'emplacement' => 'consommable',
                'effet' => ['attaque_supplementaire' => true, 'cible' => 'heros_adjacent', 'hors_marche' => true]],
            // `duree` : vocabulaire App\Engine\DureeEffet (reference/19_mots_cles_effets.md).
            // Ces deux-là portaient `duree => 0`, qui n'est pas une durée mais
            // l'absence de compteur : rien ne les retirait jamais. Force et
            // Défense sont donc des BURSTS (+2 sur un jet), là où Rage, au même
            // prix, tient tout le combat pour +1 — départ playtest.
            // SOURCE — « Potion of Strength », carte de trésor de BASE (© 2021
            // Hasbro) et de First Light (© 2024), photographiées par René le
            // 2026-10-16 (reference/16 §7.4). Même effet sur les deux éditions :
            // +2 dés au PROCHAIN jet d'attaque, une seule fois.
            // ⚠ PRIX 150 NON SOURCÉ : la carte de trésor n'en porte pas, et la
            // potion ne figure pas parmi les 15 potions vendues (reference/16
            // §2.1bis). Valeur du projet, à remplacer dès qu'une source existe.
            // Carte de trésor SANS PRIX → `hors_marche` (René, 2026-10-16) : ni à
            // l'étal, ni revendable ; trouvable en fouille et buvable.
            // ⚠ ÉCART ASSUMÉ, décision de René (2026-11-06, en partie : « une potion de force devrait aussi donner un
            // bonus de 2 dés au test de force ») : la carte ne parle que de l'attaque. `bonus_des_body` donne les mêmes
            // +2 dés au prochain jet de Body, et la potion paie au PREMIER des deux (`MoteurSorts::consommerBonusJetBody()`).
            ['nom' => 'Potion de force', 'categorie' => 'consommable', 'prix_base' => 150, 'emplacement' => 'consommable',
                'effet' => ['bonus_des_attaque' => 2, 'bonus_des_body' => 2, 'duree' => 'prochaine_attaque', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent', 'hors_marche' => true]],
            // SOURCE — « Potion of Defense », carte de trésor de BASE (© 2021
            // Hasbro) et de First Light (© 2024), photographiées par René le
            // 2026-10-16 (reference/16 §7.4). Même effet sur les deux éditions :
            // +2 dés au PROCHAIN jet de défense, une seule fois.
            // ⚠ PRIX 150 NON SOURCÉ, comme la Potion de force : ni la carte de
            // trésor ni les 15 potions vendues (reference/16 §2.1bis) ne le
            // donnent. Valeur du projet, à remplacer dès qu'une source existe.
            // Carte de trésor SANS PRIX → `hors_marche` (René, 2026-10-16) : ni à
            // l'étal, ni revendable ; trouvable en fouille et buvable.
            ['nom' => 'Potion de défense', 'categorie' => 'consommable', 'prix_base' => 150, 'emplacement' => 'consommable',
                'effet' => ['bonus_des_defense' => 2, 'duree' => 'prochaine_defense', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent', 'hors_marche' => true]],

            // ----- Artefacts UNIQUES (doc 04 §4/§6, reference/16 §9) -----
            //
            // ⚠ SOURCE REMPLACÉE le 2026-09-03 : les 59 CARTES OFFICIELLES
            // (`artifacts_part1.pdf` / `artifacts_part2.pdf`, © 2021-2023
            // Hasbro, photos de René) succèdent au paquet fan
            // `sjeng-artefacts.pdf` de Ye Olde Inn — même bascule que
            // l'armurerie le 2026-08-15 et les sorts le 2026-09-02. Elles
            // donnent 34 artefacts distincts et 19 sorts de parchemin.
            //
            // CINQ de nos artefacts n'avaient AUCUNE carte et sont supprimés
            // (migration `retirer_artefacts_hors_source`) : Capuche du
            // Magister, Runes naines, Sceptre de Mémoire, Baguette de
            // Galimatias, Parchemin de Sorts. Même ménage que les douze pièces
            // d'armurerie inventées par le paquet fan.
            //
            // ⚠ La RÈGLE du Sceptre de Mémoire (un sort épargné sur un
            // bouclier noir) a d'abord été reversée sur les talents Chant
            // runique et Appel de la forêt, puis abandonnée le 2026-09-25
            // (René) : ils gardent désormais le sort qui abat un monstre, sans
            // dé (`garde_sort_qui_tue`).
            //
            // On ne porte que les cartes dont le moteur sait DÉJÀ appliquer
            // l'effet ; les autres sont recensées avec ce qui leur manque dans
            // `config/cartes.php` — une carte portée à moitié est une règle
            // promise et jamais tenue.
            //
            // Elles REMPLACENT 7 artefacts inventés (Lame d'Aube, Kriss du
            // Fossoyeur…) qui n'étaient que des armes à dés croissants — 4, 5,
            // puis 6 dés — là où un vrai artefact a un POUVOIR : frapper deux
            // fois un orque, blesser à coup sûr, porter des PV en plus. La
            // montée en dés seule finissait par rendre l'armurerie inutile.
            //
            // Jamais à l'achat (PhaseMarche filtre `rarete != unique`), jamais
            // revendables, jamais forgeables (Forge les refuse). Seule source :
            // le coffre désigné d'une quête — au plus UN artefact par quête.
            //
            // Rappel de règle : `des_attaque` REMPLACE la valeur du porteur
            // (l'arme fait l'attaque, doc 03 §8) tandis que `des_defense` s'AJOUTE.

            // « The sword Orcs Bane allows you to roll two combat dice in
            // attack. You may attack TWICE if you are fighting Orcs. »
            ['nom' => 'Fléau des Orques', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 900, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
                // `est_une` : « c'est une épée courte » (Avalon Hill, errata 2021 B2).
                'effet' => ['des_attaque' => 2, 'attaque_double_contre' => ['Orque'], 'est_une' => 'Épée courte']],
            // « Spirit Blade allows you to roll three combat dice in attack OR
            // four dice in attack against undead creatures such as Skeletons,
            // Zombies and Mummies. » — les trois noms sont ceux de la carte,
            // pas une famille inventée.
            ['nom' => 'Lame des Esprits', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 1100, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
                'effet' => ['des_attaque' => 3, 'des_attaque_contre' => ['noms' => ['Squelette', 'Zombie', 'Momie'], 'des' => 4]]],
            // « This weapon always inflicts one Body Point of damage. It may be
            // thrown at any monster or player visible to the owner. The dagger
            // is lost once thrown. It cannot be used on an adjacent target. »
            // La carte SOURCE enfin la destruction de l'arme lancée, que notre
            // `jetable` appliquait sans que rien ne l'atteste (reference/16 §10).
            ['nom' => 'Dague de jet magique', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 700, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_legere',
                'effet' => ['degats_fixes' => 1, 'jetable' => true, 'portee' => 'distance', 'inutilisable_adjacent' => true]],

            // « Borin's Armour allows you to roll 2 extra combat dice in
            // defence. May be combined with a helmet and a shield. » — le cumul
            // est acquis depuis que le casque a son slot ; ce qui reste propre à
            // l'artefact, c'est l'ABSENCE de malus de déplacement, « unlike
            // normal plate mail » (LR p. 7).
            ['nom' => 'Armure de Borin', 'categorie' => 'armure', 'metallique' => true, 'rarete' => 'unique', 'prix_base' => 1200, 'emplacement' => 'armure', 'tag_equipement' => 'armure_legere',
                'effet' => ['des_defense' => 2]],

            // Talismans : ni dés d'attaque ni dés de défense, mais des PV
            // MAXIMUM en plus — d'où leur propre emplacement, sans quoi ils
            // auraient concurrencé une vraie armure pour un bénéfice d'une autre
            // nature. Les quatre bijoux de classe sont la même carte déclinée
            // (« adds 2 Body points and 1 Mind point to the … totals »), une par
            // héros : Amulet of the North, Elven Bracers, Magister's Hood,
            // Dwarven Runestones.
            ['nom' => 'Talisman du Savoir', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 800, 'emplacement' => 'talisman',
                'effet' => ['bonus_pv_mind_max' => 1]],
            // TALISMAN DU SAVOIR MAUDIT (Prophecy of Telor, G0052 p. 10, « The Remaining Quests », chantier RESTES-TALISMAN,
            // 2026-10-29). La MÊME carte que le Talisman du Savoir (Talisman of Lore), avec les règles de son porteur.
            // Ligne DISTINCTE (plan Telor Q1, retenu par René) : une campagne qui tire le talisman ordinaire ne reçoit pas
            // la malédiction. Boîte `prophecy_telor` : il ne sort que sous ce thème, par le coffre d'artefact.
            //  - `bonus_pv_mind_max` : l'effet de la carte (identique au Talisman du Savoir, lu tel quel) ;
            //  - `inamovible` : « The bearer cannot remove the talisman » (écart : la pénalité d'1 PV est inatteignable) ;
            //  - `fardeau_debut_de_tour` : « roll 2 red dice at the beginning of each of the bearer's turns » ;
            //  - `sorts_dread_porteur` : « knows two Dread spells: Lightning Bolt and Firestorm » — nos Éclair de Chaos et
            //    Tempête de feu (`SortDreadSeeder`).
            // `prix_base` : celui de la carte Talisman of Lore déjà porté ; un artefact `unique` ne s'achète ni ne se vend.
            ['nom' => 'Talisman du Savoir maudit', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 800, 'emplacement' => 'talisman',
                'boite' => 'prophecy_telor',
                'effet' => [
                    'bonus_pv_mind_max' => 1,
                    'inamovible' => true,
                    'fardeau_debut_de_tour' => ['des' => 2, 'perte_pv_body' => 1, 'compagnon_meme_zone' => 1, 'compagnon_adjacent' => 2],
                    'sorts_dread_porteur' => ['Éclair de Chaos', 'Tempête de feu'],
                ]],
            // « This magical cloak […] can be worn only by the wizard, giving
            // them 1 extra Defend die. » Première ARMURE du magicien qui vienne
            // d'une carte : `armure_magicien` est le tag qu'il est seul à
            // porter, la restriction tient donc sans règle nouvelle.
            // « Restores 2 lost Body Points once per quest. If the wearer's
            // Body Points are reduced to 0, use immediately. »
            //
            // ⚠ La seconde phrase EST la réaction de soin d'urgence, écrite
            // pour les potions le 2026-08-13. Le bracelet se PORTE — il n'est
            // pas un consommable —, d'où l'ouverture de `soinsDisponibles()`
            // aux pièces portées à charges : une famille de plus dans la même
            // liste blanche, avec sa propre `cle`.
            ['nom' => 'Bracelet de Guérison', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 900, 'emplacement' => 'talisman',
                'effet' => ['activable' => true, 'cible' => 'soi', 'cout' => 'action', 'frequence' => 'une_fois_par_quete',
                    'soin_pv_body' => 2]],

            // « Weapon — This ornate dagger gives you 1 Attack die. ONCE PER
            // QUEST, when you attack with the dagger your target may not defend
            // themselves as the weapon passes through their armor. »
            //
            // ⚠ `ignore_defense_monstre` existait en TALENT (Flèche perçante) ;
            // il se lit désormais aussi sur un buff, donc l'artefact l'atteint
            // par le même chemin que la Longue épée de Fortune sa relance.
            // La valeur 99 dit « toute la défense » : le résolveur retranche, et
            // `max(0, …)` plafonne — la carte ne laisse aucun dé à la cible.
            ['nom' => 'Lame Fantôme', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 900, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_legere',
                // `est_une` : « c'est une dague » (Avalon Hill, errata 2021 B2).
                'effet' => ['des_attaque' => 1, 'est_une' => 'Dague',
                    'activable' => true, 'cible' => 'soi', 'cout' => 'gratuit', 'frequence' => 'une_fois_par_quete',
                    'ignore_defense_monstre' => 99, 'duree' => 'prochaine_attaque',
                    'condition_appliquee' => 'Perce-armure']],

            // « Weapon — This long blade enables you to attack diagonally and
            // gives you 3 Attack dice. ONCE PER QUEST, the hero may use its
            // power to reroll 1 Attack die. May not be used by the wizard. »
            //
            // ⚠ Aucun lecteur nouveau : les 3 dés et la diagonale sont des
            // propriétés d'arme déjà lues, et la relance passe par le MÊME
            // chemin que la Potion de bataille — `relance_des_attaque` est lu
            // sur un BUFF, qu'un artefact activable sait poser aussi bien
            // qu'une potion. La cadence « une fois par quête » est la charge.
            ['nom' => 'Longue épée de Fortune', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 1100, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_courante',
                'effet' => ['des_attaque' => 3, 'attaque_diagonale' => true,
                    'activable' => true, 'cible' => 'soi', 'cout' => 'gratuit', 'frequence' => 'une_fois_par_quete',
                    'relance_des_attaque' => 1, 'duree' => 'prochaine_attaque',
                    'condition_appliquee' => 'Main sûre']],

            // « This long ancient staff […] can be used only by the wizard,
            // giving them 2 Attack dice and the ability to strike diagonally. »
            //
            // ⚠ `arme_magicien` est un tag NEUF, et il fallait bien qu'il le
            // soit : le magicien ne portait que `arme_legere`, que trois autres
            // classes ont aussi — lui donner le bâton par là l'aurait ouvert à
            // tout le monde, et la carte dit « only by the wizard ».
            ['nom' => 'Bâton du Magicien', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 1000, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_magicien',
                'effet' => ['des_attaque' => 2, 'attaque_diagonale' => true]],

            // « This small bottle of pearly liquid brings a dead hero back to
            // life, restoring all of their Body and Mind Points. »
            //
            // ⚠ Notre moteur n'a pas de mort, seulement `tombe` : « ramener à la
            // vie » se rend par relever le héros ET remettre ses deux jauges au
            // départ — `restaure_jauges_depart`, que la Potion de restauration
            // supérieure porte déjà. L'écart est nommé plutôt que gommé.
            ['nom' => 'Élixir de Vie', 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 1500, 'emplacement' => 'consommable',
                'effet' => ['activable' => true, 'cible' => 'heros', 'cout' => 'action',
                    'restaure_jauges_depart' => true, 'releve' => true]],

            // ---- Trois artefacts ACTIVABLES (2026-09-03) ----
            //
            // Ils partagent une même nouveauté : `activable` les fait entrer
            // dans la liste « Utiliser un objet » du menu alors qu'ils ne sont
            // pas des consommables, et `cible` leur donne une victime. Tout le
            // reste — buff relu sur l'objet source, ciblage validé contre la
            // liste blanche, charge dépensée — existait déjà.

            // « Sprinkle this dust on any one hero. On their next movement,
            // they may move unseen through spaces that are occupied by
            // monsters. May only be used once. » MÊME mécanique que Voile de
            // Brume, et le lecteur `franchitFigures()` lit déjà les buffs
            // d'objet (source `potion:`) autant que ceux de sort.
            ['nom' => "Poudre d'Invisibilité", 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 500, 'emplacement' => 'consommable',
                'effet' => ['activable' => true, 'cible' => 'heros', 'cout' => 'action',
                    'franchit_figures' => true, 'duree' => 'ce_tour', 'condition_appliquee' => 'Vaporeux']],

            // « As an action, you may use the power of this cloak to become
            // insubstantial. On your next movement, you move as though the
            // spells Pass Through Rock and Veil of Mist have been cast. This
            // artifact may only be used once per quest. »
            //
            // ⚠ UNE condition affichée pour DEUX mécaniques : les lecteurs
            // relisent l'effet de l'OBJET source, pas celui de la condition —
            // `franchit_mur` et `franchit_figures` valent donc tous les deux
            // sous le seul libellé « Intangible », qui est celui que le joueur
            // comprend. En poser deux ne dirait rien de plus et doublerait les
            // lignes de la fiche.
            ['nom' => 'Cape des Ombres', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1400, 'emplacement' => 'armure',
                'effet' => ['activable' => true, 'cible' => 'soi', 'cout' => 'action', 'frequence' => 'une_fois_par_quete',
                    'franchit_mur' => true, 'franchit_figures' => true,
                    'duree' => 'ce_tour', 'condition_appliquee' => 'Intangible']],

            // « Once per quest, you may use this rod to trap a monster within
            // magical force. A trapped monster misses its next turn. The spell
            // can be resisted immediately by the monster rolling 1 red die for
            // each of their Mind Points. If a 6 is rolled, it resists. »
            //
            // Les deux moitiés existaient déjà, mais sur des SORTS : `saute_tour`
            // (Tempête) et la rupture par Mind (Sommeil). L'objet les réunit.
            ['nom' => 'Sceptre de Télékinésie', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1200, 'emplacement' => 'talisman',
                'effet' => ['activable' => true, 'cible' => 'monstre', 'cout' => 'action', 'frequence' => 'une_fois_par_quete',
                    'saute_tour' => true, 'resistance' => 'rupture_6_par_mind']],

            // « Armor — This enchanted armor grants you 1 additional Defend die.
            // When you attempt to resist the effects of a Dread spell while
            // wearing this armor, roll an additional die. »
            //
            // ⚠ La seconde moitié n'avait nulle part où s'appliquer : `MoteurDread`
            // passait l'`attribut_mind` BRUT au jet de résistance. Elle a demandé
            // un agrégateur de défense mentale, miroir de celui qui existe pour le
            // corps — et c'est lui que lisent le jet ET le contresort.
            // « You may use this artifact once per quest when any one hero is
            // reduced to 0 Body Points to instead reduce them to 1. Immediately
            // roll 1 red die ; on a 5 or 6, this artifact is lost. »
            //
            // ⚠ Le seul objet du catalogue qui se DÉTRUIT sur un jet — pas
            // épuisé, perdu. Et la première carte à ouvrir une réaction hors
            // tour : jusqu'ici seul un nœud d'arbre le pouvait.
            ['nom' => 'Cendres du Phénix', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1600, 'emplacement' => 'talisman',
                'effet' => ['plancher_pv' => true, 'frequence' => 'une_fois_par_quete']],

            ['nom' => "Écailles d'Elethorn", 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1200, 'emplacement' => 'armure', 'tag_equipement' => 'armure_legere', 'metallique' => true,
                'effet' => ['des_defense' => 1, 'bonus_des_resistance_mentale' => 1]],

            ['nom' => 'Cape du Magicien', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 700, 'emplacement' => 'armure', 'tag_equipement' => 'armure_magicien',
                'effet' => ['des_defense' => 1]],
            // « This magical ring raises a hero's Body Points by 1. » Le pendant
            // exact du Talisman du Savoir côté Body, et sans restriction.
            ['nom' => 'Anneau de Vigueur', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 800, 'emplacement' => 'talisman',
                'effet' => ['bonus_pv_body_max' => 1]],
            ['nom' => 'Amulette du Nord', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1000, 'emplacement' => 'talisman', 'tag_equipement' => 'talisman_barbare',
                'effet' => ['bonus_pv_body_max' => 2, 'bonus_pv_mind_max' => 1]],
            ['nom' => 'Brassards elfiques', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1000, 'emplacement' => 'talisman', 'tag_equipement' => 'talisman_elfe',
                'effet' => ['bonus_pv_body_max' => 2, 'bonus_pv_mind_max' => 1]],

            // Artefacts à CHARGES et d'ÉCONOMIE DE SORTS (2026-08-09). Les deux
            // mécaniques manquaient et bloquaient à elles seules six cartes ;
            // elles ont été écrites ensemble parce que trois de ces cartes ont
            // besoin des DEUX (l'anneau et la baguette de Galimatias dépensent
            // une charge pour agir sur les sorts).

            // « Only an Elf may use this bow. An arrow fired from this bow hits
            // and instantly kills any one monster within the Elf's line of
            // sight, unless the monster rolls a black shield on 1 combat die.
            // There are only 4 arrows with this bow. »
            ['nom' => 'Arc elfique de Vindication', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 1400, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_arc_long',
                // ⚠ ARBITRAGE DE RENÉ (2026-09-16), qui remplace « instantly kills » :
                // chaque flèche inflige 3 PV sans jet, sauf bouclier noir de la cible
                // sur 1 dé ; 4 flèches, puis l'arc se BRISE (`MoteurCharges`). Plus de
                // `des_attaque` : l'arc n'attaque QUE par ses flèches, et il n'existe
                // plus d'« arc vide » qui retomberait sur des dés. La portée, le
                // contact et les deux mains restent ceux d'un arc.
                'effet' => ['portee' => 'distance', 'inutilisable_adjacent' => true,
                    'deux_mains' => true, 'degats_sauf_bouclier_noir' => 3, 'charges' => 4]],

            // « The Hero holding this magical scroll may choose to skip a turn
            // trying to read it. When read, it restores all spells that Hero
            // possessed at the beginning of the quest. »
            //
            // Consommable : c'est le seul artefact à usage unique du catalogue,
            // et il a un canal — le coffre ne rend que des pièces portables,
            // mais un parchemin s'achète… non : `unique` le tient hors de
            // l'étal. Il arrive par le coffre, qui accepte désormais un
            // consommable en REPLI quand tout le portable est déjà détenu.

            // « This ring prevents the wearer from being affected by the next
            // two Fire or Chaos Fire spells they encounter. The ring turns to
            // ash after protecting the wearer from the second spell. » — deux
            // charges, chacune annulant INTÉGRALEMENT un sort de feu (immunité,
            // pas réduction : la carte dit « not affected »).
            ['nom' => 'Anneau de Feu', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 800, 'emplacement' => 'talisman',
                'effet' => ['immunite_degat' => 'feu', 'charges' => 2]],

            // « Restores any of the owner's Body Points lost by poisoning if
            // used immediately. » — même clé que l'Antidote, aucune mécanique
            // nouvelle. Elle n'attendait qu'un CANAL : depuis que le coffre
            // accepte un consommable en repli, elle en a un.
            // Même clé, même ouverture de ciblage que l'Antidote au venin
            // (2026-09-11) : soigner un compagnon empoisonné est le cas
            // d'école de la potion qu'on tend plutôt que qu'on boit.
            ['nom' => 'Plume anti-poison', 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 300, 'emplacement' => 'consommable',
                'effet' => ['retire_condition' => 'Empoisonné', 'soin_source' => 'poison', 'cible' => 'heros_adjacent']],

            // Le pouvoir du nœud Réserve arcanique, porté par un objet : les deux partagent `bonus_sort_utilise`, ils ne
            // se cumulent donc pas.
            // L'ELFE ou le MAGICIEN, deux sorts DIFFÉRENTS (René, 2026-11-05 : « This magical wand allows the Elf or
            // Wizard to cast two separate and different spells on his turn instead of one single spell »). Tag propre,
            // porté par ces deux classes seules (`ClasseHerosSeeder`) ; « différents » est la règle commune d'un sort
            // jamais lancé deux fois dans le même tour (`MoteurSorts::lanceCeTour()`).
            ['nom' => 'Baguette de Rappel', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1300, 'emplacement' => 'talisman', 'tag_equipement' => 'talisman_elfe_magicien',
                'effet' => ['second_sort_par_tour' => true]],

            // Carte © 2024 (René, 2026-11-05) : « At the beginning of each quest, you must declare which spell is stored in
            // the ring » — le sort se DÉCLARE au premier tour (fenêtre imposée, `MoteurAnneauDeSort`), il n'est plus le
            // premier lancé. Plus de `frequence` : l'état de la quête (`etat_personnage_quete.anneau_de_sort`) dit si le
            // second lancer est encore dû.
            ['nom' => 'Anneau de Sort', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 900, 'emplacement' => 'talisman',
                'effet' => ['sort_non_epuise' => true]],

            // « The Rod of Memory allows you to attempt to cast this spell as
            // often as you wish during the quest. You may roll one combat die
            // per turn. On a black shield, the chosen spell may be cast again.
            // May only be used by a Wizard. » — illimité, mais 1 chance sur 6.

            // « Immediately upon acquiring this item, the adventurer will
            // recover all spells he has used so far during this quest. It also
            // grants the wielder 2 extra Mind points. » — la restauration se
            // déclenche en L'ÉQUIPANT (une charge), le +2 Mind tient tant qu'on
            // le porte.

            // ---- Sept cartes de plus (2026-09-04) ----
            //
            // Elles attendaient toutes une mécanique, jamais un arbitrage : la
            // relance par FACE, le saut au dé de combat, un dé de déplacement en
            // plus, la téléportation, une relance imposée à l'attaquant, le
            // renvoi d'un sort de Dread et le contrôle de monstres par un héros.

            // « When using this dagger, roll 2 Attack dice. On your turn, you
            // may reroll any 1 Attack die that lands on a black shield. »
            //
            // ⚠ UN dé, et seulement le bouclier noir : `relance_des_attaque`
            // (Coup puissant, Potion de bataille) relance les ratés sans les
            // regarder, ce qui aurait donné trois relances au lieu d'une.
            // ⚠ PAS `jetable`, bien qu'elle soit une dague : sa carte ne dit rien
            // d'un lancer, et chez nous une arme lancée est DÉTRUITE. L'offrir
            // aurait mis un bouton « perdre définitivement cet artefact » dans
            // le menu, sur la foi d'une ressemblance de catégorie.
            ['nom' => 'Serre du Corbeau', 'categorie' => 'arme', 'rarete' => 'unique', 'prix_base' => 800, 'emplacement' => 'arme_principale', 'tag_equipement' => 'arme_legere',
                // `est_une` : « when using THIS DAGGER » (errata 2021 B2).
                'effet' => ['des_attaque' => 2, 'est_une' => 'Dague',
                    'relance_des_attaque_sur_face' => ['face' => 'bouclier_noir', 'nombre' => 1]]],

            // « To jump over one discovered trap per turn, roll anything but a
            // black shield on 1 combat die. »
            //
            // ⚠ Aucune restriction de classe sur la carte, et le slot `bottes`
            // naît ici : `armure` ou `talisman` les auraient mises en
            // concurrence avec une protection ou un joyau de classe, ce que rien
            // sur la carte ne demande.
            ['nom' => 'Bottes de Lièvre', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 700, 'emplacement' => 'bottes',
                'effet' => ['saut_piege_de_combat' => true, 'frequence' => 'une_fois_par_tour']],

            // « These boots grant the Elf an extra red die for movement. The Elf
            // can roll 3 dice for movement either before or after taking an
            // action. The boots wear out if the Elf rolls identical numbers on
            // any 3 dice. »
            //
            // ⚠ « avant ou après son action » est DÉJÀ notre règle pour tout le
            // monde (déplacement fractionné, E1) : la carte promet ici ce que le
            // moteur donne, comme *Parler à la Pierre* avant elle. Reste le dé.
            // ⚠ Et l'usure tombe sur un DOUBLE, pas un triple (arbitrage de
            // René) : notre jet est socle + 1d6, les bottes le portent à 2d6, et
            // un triple sur deux dés n'arrive jamais.
            ['nom' => 'Bottes elfiques', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 900, 'emplacement' => 'bottes', 'tag_equipement' => 'bottes_elfe',
                'effet' => ['de_deplacement_supplementaire' => 1, 'usure_sur_des_identiques' => true]],

            // « When invoked, this magical ring returns all heroes that the ring
            // wearer can see to the starting point of the quest. It can only be
            // used once. »
            //
            // ⚠ `charges: 1` et non une fréquence : « only once » est un TOTAL,
            // pas une cadence — l'anneau ne revient pas à la quête suivante.
            ['nom' => 'Anneau du Retour', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1300, 'emplacement' => 'talisman',
                'effet' => ['activable' => true, 'cible' => 'soi', 'cout' => 'action',
                    'ramene_heros_au_depart' => true, 'charges' => 1]],

            // « This shield grants you 1 additional Defend die. Once per quest,
            // before any one hero's Defend dice are rolled, you may use this
            // shield's power to force the attacking monster to reroll all Attack
            // dice. This artifact may not be used with the Battle Axe or Staff.
            // May not be used by the Wizard. »
            //
            // ⚠ Les deux restrictions sont GRATUITES chez nous : `bouclier` est
            // un tag que le magicien n'a pas, et `incompatible_deux_mains`
            // désigne exactement la hache de bataille et le bâton.
            ['nom' => "Bouclier de l'Aube", 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1200, 'emplacement' => 'arme_secondaire', 'tag_equipement' => 'bouclier',
                'effet' => ['des_defense' => 1, 'incompatible_deux_mains' => true,
                    'relance_attaque_monstre' => true, 'frequence' => 'une_fois_par_quete']],

            // « This magical staff enables the Elf to reflect any monster's
            // spell back at the spellcaster. The spellcaster and all other
            // monsters in the same room suffer the full effects of the spell,
            // while the Elf and their companions are immune. The staff works
            // only 5 times, then it becomes useless. »
            //
            // ⚠ Slot `talisman` : la carte ne donne AUCUN dé d'attaque, et lui
            // en inventer pour la loger en arme principale aurait été exactement
            // la valeur non sourcée que doc 16 interdit. Le bâton se porte, il
            // ne frappe pas.
            ['nom' => 'Bâton Ancien', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1500, 'emplacement' => 'talisman', 'tag_equipement' => 'talisman_elfe',
                'effet' => ['reflet_sort_dread' => true, 'charges' => 5]],

            // « This artifact enables any hero to control all skeletons in one
            // room for one turn. They can move them and make them attack during
            // this turn. The hero can make the skeletons attack each other or any
            // other monsters in the room. The Bone Wand works only once per
            // quest. »
            // ⚠ `cible: soi` — la baguette ne VISE personne. Elle fait passer de
            // camp les squelettes de la salle, qui jouent ensuite pour leur
            // compte, un à un, à la fin du tour de leur nouveau maître et dans
            // l'ordre d'initiative des monstres (arbitrage de René, 2026-09-04).
            // La version d'avant les envoyait tous sur UNE cible désignée, ce
            // que la carte ne dit pas.
            ['nom' => "Baguette d'Os", 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1400, 'emplacement' => 'talisman',
                'effet' => ['activable' => true, 'cible' => 'soi', 'cout' => 'action',
                    'controle_monstres' => ['nom_base' => 'Squelette'],
                    'frequence' => 'une_fois_par_quete']],

            // ---- Trois cartes de plus (2026-09-10) : le froid a désormais une
            // SOURCE, un lecteur `MoteurDegats::infligerMindAHeros()` a un
            // appelant réel (Gel de l'Esprit), et la couche TERRAIN blesse
            // vraiment — trois dettes du 2026-09-06 dont la raison a changé
            // depuis, réexaminées carte par carte (`config/cartes.php`).

            // « Orbe Céleste » / Sky Orb (Mage of the Mirror) : « absorbs 4
            // Mind Points of damage via 4 tokens, then becomes useless »
            // (doc 18 §3). PAS `immunite_degat` : celui-ci bloque une NATURE
            // de dégât en entier par charge (Anneau de Feu) ; l'Orbe grignote
            // un MONTANT, un jeton par point encaissé, quel que soit le sort —
            // *Gel de l'Esprit* n'a d'ailleurs aucun `type_degat`.
            ['nom' => 'Orbe Céleste', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 900, 'emplacement' => 'talisman',
                'effet' => ['absorbe_degats_mind' => true, 'charges' => 4]],

            // « Anneau de Chaleur » / Ring of Warmth (Frozen Horror) :
            // immunise contre le sort Chill, les coffres de glace (Chambre
            // forte de glace) et les rivières gelées (config/cartes.php,
            // texte transcrit depuis la carte photographiée). AUCUNE charge
            // sur la carte : `immunite_degat` sans `charges` est une immunité
            // PERMANENTE tant que la pièce est portée (comportement par défaut
            // de tout objet sans compteur, `MoteurCharges`), pas les 2 usages
            // de l'Anneau de Feu. `froid` couvre les trois clauses d'un coup :
            // un sort de type froid comme un dégât de terrain désormais typé
            // (`TerrainSeeder` : Chambre forte de glace, Rivière gelée).
            //
            // ⚠ `boite` (2026-09-24) : AUCUNE source de dégât `froid` n'existe
            // hors du thème `horreur_des_glaces` — `TerrainSeeder` ne pose ses
            // deux terrains glacés que dans ce thème (`AssembleurCarte::placerTerrains()`
            // filtre STRICTEMENT sur `boite`), et *Morsure de Froid* n'est
            // connue que par l'archétype `horreur_glacee` (config/archetypes_lanceurs.php).
            // Contrairement à l'Anneau de Feu (Kellar's Keep) — dont le `feu`
            // est infligé par des sorts de BASE dans toute campagne — cet
            // anneau ne protège de rien ailleurs : `DeckFouille::choisirArtefact()`
            // ne doit donc jamais en faire l'artefact unique d'une autre boîte.
            ['nom' => 'Anneau de Chaleur', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 1000, 'emplacement' => 'talisman', 'boite' => 'horreur_des_glaces',
                'effet' => ['immunite_degat' => 'froid']],

            // « Brassard de Glace » / Armband of Ice (Frozen Horror, Artifact Reference p. 35, transcrit dans
            // reference/18_extensions.md §3) : « This powerful item grants its wearer immunity to Mind Freeze and Chill
            // spells, plus immunity to damage from ice vaults and icy rivers for as long as it is worn. It also reduces the
            // damage from an Ice Storm spell by 1 point for the armband wearer only. » Porté le 2026-11-12 (René).
            // Quatre clauses, trois clés, chacune lue à son point de passage (`docs/regles/artefacts.md`) :
            //  - `immunite_degat: froid` : Morsure de Froid (Chill, nature froid) et les deux terrains de glace — la couture
            //    de l'Anneau de Chaleur, sans rien de neuf ;
            //  - `immunite_sorts_nommes` : Gel de l'Esprit, qui n'a AUCUNE nature (`MoteurDread::cibleMindFreeze()`) ;
            //  - `reduit_degats_de_sort` : Tempête de Glace, −1 (`MoteurDegats::infligerAHeros()`). La Tempête n'a plus de
            //    nature froid (SortDreadSeeder) : sans cela, l'immunité ci-dessus l'annulerait entière.
            // Aucune charge : immunité permanente tant que portée, comme l'Anneau de Chaleur.
            // ⚠ `prix_base` 0 : AUCUN prix imprimé sur la carte — « ⚠ non trouvé, on la trouve, on ne l'achète pas » (même
            // traitement que la Potion d'aconit, reference/18 §Mage of the Mirror). `rarete: unique` ne s'achète ni ne se revend.
            ['nom' => 'Brassard de Glace', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'talisman', 'boite' => 'horreur_des_glaces',
                'effet' => ['immunite_degat' => 'froid',
                    'immunite_sorts_nommes' => ["Gel de l'Esprit"],
                    'reduit_degats_de_sort' => ['sort' => 'Tempête de Glace', 'points' => 1]]],

            // « Raquettes de Vitesse » / Snowshoes of Speed (Frozen Horror) :
            // « +2 cases de déplacement et annule la glace glissante.
            // Utilisables seulement dans les quêtes glacées » — ajoute au
            // socle en PERMANENCE, comme `deplacement_sans_d6` (Armure de
            // plates) modifie le tirage, mais bornée cette fois
            // à `groupes.theme_bestiaire === horreur_des_glaces`
            // (`Equipement::bonusDeplacementActif()`) : « région gelée »
            // n'étant définie nulle part au-delà du nom, le thème de boîte
            // FIGÉ est la plus proche notion de « région » que le moteur
            // connaisse (arbitrage écrit, config/cartes.php).
            //
            // ⚠ `boite` (2026-09-24) : sans elle, `DeckFouille::choisirArtefact()`
            // pouvait faire de CET objet l'artefact unique du coffre de fin de
            // donjon d'une campagne de jungle — où il n'aurait plus jamais servi
            // à rien (`bonusDeplacementActif()` rend 0 hors `horreur_des_glaces`)
            // — grillant au passage la seule récompense d'artefact de la quête.
            ['nom' => 'Raquettes de Vitesse', 'categorie' => 'armure', 'rarete' => 'unique', 'prix_base' => 700, 'emplacement' => 'bottes', 'boite' => 'horreur_des_glaces',
                'effet' => ['bonus_deplacement_porte' => 2, 'annule_glace_glissante' => true]],

            // « Bone Battleaxe » / « Bone Longsword » (Against the Ogre Horde
            // p. 8, p. 13, quête 4 note C) : voir `$armeEnOs` en tête de
            // méthode pour la dérivation et la justification de `rarete:
            // 'unique'`. Même `effet`/`tag_equipement` que leur arme
            // ordinaire — un barbare qui trouve la hache en os combat
            // exactement comme avec la hache normale, seuls le prix et le
            // matériau changent.
            $hacheDeBatailleEnOs,
            $epeeLongueEnOs,

            // ----- Armures (6 cartes) -----
            //
            // Elles se CUMULENT, comme au plateau : casque (slot propre depuis
            // le 2026-08-08) + corps + bouclier. Défense maximale 2 + 1 + 2 + 1
            // = 6, la valeur du livret officiel (LR p. 7).
            //
            // ⚠ Les BRASSARDS n'ont AUCUNE restriction de classe sur leur
            // carte officielle : « These hardened leather bracers give you 1
            // extra Defend die. May be combined with the helmet and/or shield. »
            // Nous en faisions une pièce réservée au magicien (`armure_magicien`,
            // repris du paquet fan) — le tag saute, tout le monde peut les
            // porter, le magicien compris. La Cape de protection, elle, n'a pas
            // de carte : elle disparaît du catalogue.
            ['nom' => 'Casque', 'categorie' => 'armure', 'metallique' => true, 'prix_base' => 125, 'emplacement' => 'casque', 'tag_equipement' => 'armure_legere',
                'effet' => ['des_defense' => 1]],
            ['nom' => 'Bouclier', 'categorie' => 'armure', 'prix_base' => 150, 'emplacement' => 'arme_secondaire', 'tag_equipement' => 'bouclier',
                // « May not be used with the battle axe or the staff » : chez
                // nous c'est `incompatible_deux_mains`, et les deux armes que la
                // carte nomme sont précisément nos deux `deux_mains` de base.
                'effet' => ['des_defense' => 1, 'incompatible_deux_mains' => true]],
            ['nom' => 'Cotte de mailles', 'categorie' => 'armure', 'metallique' => true, 'prix_base' => 500, 'emplacement' => 'armure', 'tag_equipement' => 'armure_legere',
                'effet' => ['des_defense' => 1]],
            // ⚠ `tag_equipement` est déclaré NULL EXPLICITEMENT, et pas
            // simplement omis : `updateOrCreate` n'écrit que les colonnes qu'on
            // lui donne, donc une base déjà semée aurait gardé l'ancien
            // `armure_magicien` — les Brassards seraient restés réservés au
            // magicien sur les bases existantes, et ouverts à tous sur les
            // neuves. Constaté au re-seed du 2026-08-15.
            //
            // ⚠ CUIR, pas métal : « These HARDENED LEATHER bracers ». Les
            // marquer `metallique` (2026-08-22) les fermait au Druide et au
            // Rogue et coûtait son dé au Barde — corrigé par migration le
            // 2026-10-01 (`brassards_en_cuir`, errata 2021 B1).
            ['nom' => 'Brassards', 'categorie' => 'armure', 'metallique' => false, 'prix_base' => 550, 'emplacement' => 'armure', 'tag_equipement' => null,
                'effet' => ['des_defense' => 1]],
            // Carte OFFICIELLE 2021 : « +2 dés de défense, mais 1 seul dé
            // rouge de mouvement » (René, 2026-09-24 — remplace la valeur
            // chiffrée `malus_deplacement: 2` de la conversion fan Sjeng, non
            // sourcée). Chez nous (base + UN SEUL d6), retirer un dé retire LE
            // SEUL dé : `deplacement_sans_d6` est donc un booléen, pas un
            // chiffre — voir la migration `armure_de_plates_perd_le_de`.
            ['nom' => 'Armure de plates', 'categorie' => 'armure', 'metallique' => true, 'prix_base' => 850, 'emplacement' => 'armure', 'tag_equipement' => 'armure_lourde',
                'effet' => ['des_defense' => 2, 'deplacement_sans_d6' => true]],

            // ===== Wizards of Morcar (artefact, doc 18 §6, lot 1b, 2026-10-06) =====
            // DRAKEHIDE CUIRASS — « non-metal armor, +1 Defend die, fixes your
            // movement at 8 spaces instead of rolling the dice, may be
            // combined with the helmet and/or shield, cannot be worn by the
            // Wizard ». Trouvée dans le trésor de Boroush (quête 5), jamais
            // achetée ni vendue — `prix_base: 0`, comme les armes en OS
            // juste au-dessus : aucun prix sourcé.
            // ⚠ `tag_equipement` reste `null` : aucune maîtrise n'est exigée
            // (la carte ne restreint QU'une classe, par son nom, pas par un
            // tag de poids) — c'est `classe_interdite` (migration dédiée,
            // `Equipement::estAccessible()`) qui porte le refus, seul.
            // ⚠ `des_defense` (et NON `bonus_des_defense`) : une pièce PORTÉE ne
            // se lit que par `des_defense` (`Equipement::defenseDeLaPiece()`).
            // `bonus_des_defense` est le bonus RELATIF des améliorations de Forge
            // et des potions ; la Cuirasse le portait et ne gagnait pas son dé
            // (défense 2 → 2, mesuré 2026-10-09). Le registre le tient désormais
            // dans les deux sens (`ObjetsFonctionnelsTest`).
            ['nom' => 'Cuirasse de Peau de Dragon', 'categorie' => 'armure', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'armure', 'tag_equipement' => null, 'classe_interdite' => 'magicien',
                'effet' => ['des_defense' => 1, 'deplacement_fixe' => 8]],

            // URDYN THE UNMAKER (Wizards of Morcar, artefact — vague 2B,
            // 2026-10-08). Carte (artefacts_p01) : « The enchanted hammer of a
            // master artificer. […] When using this hammer, roll 2 Attack dice,
            // or 4 if attacking a magical construct (Dreadshifter, Golem). »
            // ⚠ AUCUN mot-clé neuf : `des_attaque_contre` (`{des, noms}`) existe
            // pour la Lame des Esprits — « 4 dés contre Squelette, Zombie,
            // Momie » —, lu par `ResolveurTour::desArmeContre()` sur `nom_base`
            // (le nom de CATALOGUE, jamais l'habillage). Le plan écrivait
            // « jamais `type_monstre_cible` » : la clause par NOMS suffit, puisque
            // la carte nomme ses deux cibles. Cela reportait la carte « en
            // attendant Golem/Dreadshifter » : ils sont au catalogue depuis cette
            // vague (`MonstreSeeder`, boîte `wizards_of_morcar`).
            // `tag_equipement` reste `null` : la carte ne restreint aucune classe,
            // et en inventer un serait l'invention que doc 16 §2.1bis interdit.
            ['nom' => 'Urdyn le Défaiseur', 'categorie' => 'arme', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'arme_principale', 'tag_equipement' => null,
                'effet' => ['des_attaque' => 2,
                    'des_attaque_contre' => ['noms' => ['Golem', 'Dreadshifter'], 'des' => 4]]],

            // ===== THE CRYPT OF PERPETUAL DARKNESS (G1798, chantier EXT-CRYPTE, 2026-10-23) =====
            // Les DEUX artefacts propres à la boîte : le livret imprime leur texte (p. 4, « Artifact Cards ») —
            // aucune photo, comme la Cuirasse et Urdyn. Boîte `crypte_tenebres` (thème allumé le 2026-10-23) : ces
            // pièces ne sortent d'un coffre que sous la Crypte (`DeckFouille::choisirArtefact()`).

            // « Dragon Spear: Weapon—A long magical spear of dwarven make. When using it, roll 3 Attack dice, or
            // roll 4 if attacking a dragon. This weapon may be used to attack diagonally. May not be used by the
            // wizard. » — 3 dés, 4 contre un dragon : `des_attaque_contre` lu sur `nom_base` (`ResolveurTour::
            // desArmeContre()`). Le catalogue n'a PAS de famille « dragon » : « un dragon » se déclare par la
            // liste de ses noms — le Dragon de First Light et Venim le Dragon. `attaque_diagonale` : la clé
            // existante. « May not be used by the wizard » : `classe_interdite`, comme la Cuirasse de Peau de
            // Dragon. ⚠ `metallique` : non trouvé dans le livret (la matière n'est pas dite) — `false` par défaut,
            // donc à l'abri de la Rouille : à trancher.
            ['nom' => 'Lance du Dragon', 'categorie' => 'arme', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'arme_principale', 'tag_equipement' => null,
                'classe_interdite' => 'magicien', 'boite' => 'crypte_tenebres',
                'effet' => ['des_attaque' => 3,
                    'des_attaque_contre' => ['noms' => ['Dragon', 'Venim le Dragon'], 'des' => 4],
                    'attaque_diagonale' => true]],

            // « Crown of Shadows: Armor—This helmet gives you 1 extra Defend die and allows you to see normally in
            // darkness, both magical and nonmagical. » — la moitié « 1 dé de défense » est portée (`des_defense`,
            // slot `casque`, comme la Diadème de braise). La moitié « voir dans le noir » l'est aussi depuis le lot K6
            // (2026-11-19) : `vision_nocturne`, lue par l'obscurité magique d'une quête construite du mode classique
            // (`Classique\ObscuriteMagique`) — l'écart du 2026-10-23 est levé (migration `2026_11_19_120000`).
            // ⚠ `metallique` : non trouvé (comme la Lance).
            ['nom' => 'Couronne des Ténèbres', 'categorie' => 'armure', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'casque', 'tag_equipement' => null, 'boite' => 'crypte_tenebres',
                'effet' => ['des_defense' => 1, 'vision_nocturne' => true]],

            // « A hero can release the mouse in front of any closed door in any quest to receive a telepathic
            // message about what monsters and furniture lie behind the door (if any). When the mouse is used once
            // in this way, it scurries off. » (G1798 p. 9, note B ; quête 5 p. 15 note C : « make the game master
            // place everything visible in that room before they enter »). Trouvée par une FOUILLE (quête 2, note B ;
            // quête 5, note C), donc une carte de trésor du paquet, lue par `DeckFouille::cartesCrypte()`.
            // Objet à charge UNIQUE : `charges: 1` est un TOTAL, posé sur la ligne d'inventaire et jamais rechargé
            // (pas de `frequence`) — c'est le total de toute la campagne. L'objet se brise à zéro
            // (`MoteurCharges::detruire()`, journalisé). Lu par `ResolveurTour::lacherSouris()`.
            // ⚠ Prix et rareté : aucun prix imprimé (⚠ non trouvé) — `prix_base` 0 et `rarete: unique`, donc jamais
            // vendue (`PhaseMarche::REFUS_VENTE_UNIQUE`).
            ['nom' => 'Souris familière', 'categorie' => 'outil', 'rarete' => 'unique', 'prix_base' => 0,
                'emplacement' => 'consommable', 'boite' => 'crypte_tenebres',
                'effet' => ['charges' => 1, 'lacher_derriere_porte' => true]],

            // ===== JUNGLES OF DELTHRAK — LE BUTIN (chantier A, 2026-10-09) =====
            //
            // Les six artefacts du « Treasure and Artifact Reference » (livret
            // F9907 p. 50, page 26 du PDF, relue sur le rendu PNG) et les deux
            // trésors-valeurs. `boite: 'jungles_delthrak'` les réserve à ce
            // thème (`DeckFouille::choisirArtefact()` et `cartesDelthrak()`) :
            // le Brassard du Garde-Crocs n'a aucun usage dans une campagne qui
            // n'a pas de Raptor à appeler, les Brassards du Sauvage aucune
            // jungle à traverser. Aucun prix de carte (`prix_base: 0`, comme
            // tout artefact : la carte n'en porte pas, et `rarete: unique` les
            // tient hors de l'étal et de la revente).
            //
            // ⚠ AUCUNE de ces pièces ne restreint une classe par un tag de
            // poids — leurs cartes ne le font pas ; le Magicien est écarté du
            // Girdle par `classe_interdite`, comme la Cuirasse de Peau de Dragon.

            // « This ancient circlet is inset with a fiery red gem. It raises
            // your maximum Body Points by 1 and grants you 1 additional Defend
            // die. May not be combined with the helmet. » — le SLOT `casque` dit
            // « pas avec le casque » sans clé neuve : monter l'un renvoie l'autre
            // au sac. `des_defense` (pièce portée) et `bonus_pv_body_max` existent.
            ['nom' => 'Diadème de braise forgée', 'categorie' => 'armure', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'casque', 'tag_equipement' => null, 'boite' => 'jungles_delthrak',
                'effet' => ['des_defense' => 1, 'bonus_pv_body_max' => 1]],

            // « Armor—These magical leather bracers grant you 1 additional
            // Defend die. While wearing these bracers, you move unaffected
            // through squares containing furniture and hindering terrain. You
            // may also add 2 squares to your movement roll. May be combined with
            // the helmet and/or shield. » — du CUIR (`metallique: false`) en slot
            // `armure`, comme les Brassards ordinaires : cumulables avec casque
            // et bouclier, exclusifs d'une cotte de mailles.
            ['nom' => 'Brassards du Sauvage', 'categorie' => 'armure', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'armure', 'tag_equipement' => null, 'boite' => 'jungles_delthrak',
                'effet' => ['des_defense' => 1, 'franchit_mobilier' => true, 'ignore_terrain_entravant' => true,
                    'bonus_deplacement_inconditionnel' => 2]],

            // « Use this magical armlet to call forth a Raptor animal ally. If
            // the Raptor is defeated, the armlet's power goes dormant. Its power
            // replenishes if the hero completes two quests without its
            // assistance. This artifact may only be used once per quest. »
            // `cout: action` est NOTRE arbitrage (la carte ne dit pas ce que
            // coûte le geste) : même parti que le Cor des Hearthkin, l'autre
            // objet qui pose des alliés. La fiche de l'allié est celle du
            // *Raptor Ally* de la boîte (« Raptor apprivoisé », MercenaireSeeder).
            ['nom' => 'Brassard du Garde-Crocs', 'categorie' => 'armure', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'talisman', 'tag_equipement' => null, 'boite' => 'jungles_delthrak',
                'effet' => ['activable' => true, 'cible' => 'soi', 'cout' => 'action',
                    'frequence' => 'une_fois_par_quete',
                    'appelle_allie' => ['mercenaire' => 'Raptor apprivoisé', 'dormance_quetes' => 2]]],

            // « This legendary relic is crafted from precious cobalt gemstone. It
            // imbues you with poise and assurance. While wielding this artifact,
            // roll 2 Attack dice against any one monster in your line of sight. »
            // Une arme à distance de 2 dés : `portee: distance` ouvre à elle seule
            // la ligne de vue ; PAS d'`inutilisable_adjacent` — la carte ne dit pas
            // qu'on ne peut pas viser un monstre au contact, elle dit « any one
            // monster in your line of sight ».
            ['nom' => 'Le Crâne de Saphir', 'categorie' => 'arme', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'arme_principale', 'tag_equipement' => null, 'boite' => 'jungles_delthrak',
                'effet' => ['des_attaque' => 2, 'portee' => 'distance']],

            // « This enchanted girdle grants you 1 additional Attack die on all
            // non-ranged weapon attacks. May not be used by the wizard. » Une
            // ceinture se porte : slot `talisman`, celui des pièces qui ne sont ni
            // armure ni arme (Baguette d'Os, Anneaux).
            ['nom' => 'Ceinture de Puissance', 'categorie' => 'armure', 'metallique' => false, 'rarete' => 'unique',
                'prix_base' => 0, 'emplacement' => 'talisman', 'tag_equipement' => null, 'classe_interdite' => 'magicien',
                'boite' => 'jungles_delthrak',
                'effet' => ['des_attaque_au_contact' => 1]],

            // TRÉSORS-VALEURS. « This rare gemstone is prized by Delthrak's
            // inhabitants and can be sold for 75 gold coins. » / « This piece of
            // elegant dwarven artistry is worth 50 gold coins. » `categorie:
            // tresor` (migration 2026_10_09_110000) : ni arme, ni outil, ni potion.
            // `prix_base` EST la valeur de la carte ; `valeur_marchande` dit que
            // le marché la verse EN ENTIER (`PhaseMarche::reventePour()`) au lieu
            // des 50 % ordinaires. Jamais à l'étal (`PhaseMarche::ouvrir()` écarte
            // la catégorie) ; rareté `commune` par le prix, mais JAMAIS `unique` :
            // un artefact ne se revend pas, un trésor, si.
            ['nom' => 'Cœur d\'émeraude de Delthrak', 'categorie' => 'tresor', 'prix_base' => 75, 'emplacement' => 'sac',
                'boite' => 'jungles_delthrak', 'effet' => ['valeur_marchande' => 75]],
            ['nom' => 'Relique naine ancienne', 'categorie' => 'tresor', 'prix_base' => 50, 'emplacement' => 'sac',
                'boite' => 'jungles_delthrak', 'effet' => ['valeur_marchande' => 50]],

            // ----- Outils -----
            ['nom' => 'Trousse à outils', 'categorie' => 'outil', 'prix_base' => 250, 'emplacement' => 'sac',
                'effet' => ['permet_desamorcage' => true]],

            // ----- Potion de soin (HORS ÉTAL, prix NON SOURCÉ) -----
            // ⚠ Ce n'est PAS la fiole du deck de trésor : le deck donne la Fiole
            // de soin (1d6, `unique`). Cette potion à montant fixe (4 PV) n'a pas
            // de prix sourcé : son 100 po est ⚠ non trouvé (reference/16 §10).
            // `hors_marche` : ni à l'étal, ni revendable — « prix non sourcé ; la
            // Potion de guérison sourcée, 500 po, reste en vente — René 2026-10-16 ».
            // Elle reste utilisable si on la possède, et la migration
            // `2026_10_16_120000` pose la même clé sur la ligne existante.
            ['nom' => 'Potion de soin', 'categorie' => 'consommable', 'prix_base' => 100, 'emplacement' => 'consommable',
                'effet' => ['soin_pv_body' => 4, 'cible' => 'heros_adjacent', 'hors_marche' => true]],

            // ----- Les 15 potions officielles (`potions.pdf`, doc 16 §2.1bis) -----
            //
            // Trois sont réservées au BARBARE et deux à l'ELFE : c'est le texte
            // des cartes, et c'est la première fois qu'un consommable porte une
            // restriction de classe. Elle passe par `tag_equipement`, comme
            // toutes les autres, et `MoteurPotions::boire()` la fait respecter —
            // désormais sur le BUVEUR (voir la note `cible` plus haut), ce qui
            // se prouve précisément sur les deux réservées à l'Elfe ci-dessous :
            // un non-Elfe peut porter Rappel/Vision et les tendre à un Elfe
            // adjacent, jamais se les boire à lui-même.
            ['nom' => 'Potion de dextérité', 'categorie' => 'consommable', 'prix_base' => 100, 'emplacement' => 'consommable',
                // « adds 5 movement squares to your next dice roll OR guarantees
                // one successful pit jump » — les deux moitiés sont posées
                // ensemble, le joueur prend celle que sa situation lui offre.
                'effet' => ['bonus_deplacement' => 5, 'saut_fosse_automatique' => true, 'une_par_tour' => true,
                    'duree' => 'ce_tour', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de bataille', 'categorie' => 'consommable', 'prix_base' => 200, 'emplacement' => 'consommable',
                'effet' => ['relance_des_attaque' => true, 'duree' => 'prochaine_attaque', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent']],
            // ----- Spirit Queen's Torment (G0053 p. 13, quête 4, note B) -----
            // « The Orc and Goblins have been brewing strange concoctions on this table; three potions can be found. If a hero
            // drinks one, they roll 1 combat die. A different effect takes place for each roll result. » Le livret ne NOMME pas
            // cette potion : « Potion de fortune » est notre libellé, la donnée est celle du texte. Aucun prix n'est écrit :
            // `prix_base` 0 (⚠ non trouvé), et `hors_marche` — elle ne se vend pas, elle se trouve. La Potion de bataille, dont
            // elle reprend l'effet sur une face « crâne », se lit au catalogue (`MoteurPotions::tirerFortune()`), jamais recopiée.
            ['nom' => 'Potion de fortune', 'categorie' => 'consommable', 'prix_base' => 0, 'emplacement' => 'consommable',
                'effet' => ['tirage_de_combat' => [
                    'bouclier_blanc' => ['soin_pv_body_de' => true],   // « roll 1 red die and restore that many Body Points »
                    'crane' => ['potion' => 'Potion de bataille'],     // « immediately take on the effects of a Potion of Battle »
                    'bouclier_noir' => ['perte_pv_body' => 1],         // « they lose 1 Body Point »
                ], 'hors_marche' => true]],
            // CLÉ DE LAITON (Mage of the Mirror, F7539 p. 6, « Brass Key » : « This key is used to open a portcullis in several
            // quests. The brass key tile is given to the hero who finds the key. ») — aucun prix imprimé : `prix_base` 0 (⚠ non
            // trouvé), `hors_marche` (ni à l'étal, ni revendable), rareté `unique` (jamais tirée dans une table de butin), et QUITTE
            // le sac en fin de quête (`objet_de_quete`, F2 du plan restes 2026-10-29). Elle se trouve dans un râtelier : la première
            // fouille de celui-ci la donne (`ResolveurTour::resoudreFouilleMobilier()`, `objet_fixe` posé par l'assembleur).
            // « Glyph Key Scroll » (livret de quêtes de First Light, p. 6) : « Use this scroll at any time to destroy a
            // discovered magical glyph, no action required. This scroll has no effect on magical glyphs disturbed by
            // looting. After you use this scroll, it disappears. » Objet que la QUÊTE donne (q. 6 : « Ask which hero will
            // carry the Glyph Key Scroll ») : `tresor`, comme la clé de laiton — hors marché, hors des pioches
            // d'artefacts, retiré du sac à la fin de la quête. Mode classique (lot K6, 2026-11-19) : son seul lecteur est
            // le glyphe d'une quête construite (`Classique\Glyphes`) ; l'écart du 2026-10-23 (aucun glyphe en donjon
            // généré) est levé.
            ['nom' => 'Parchemin-clé des glyphes', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'effet' => ['hors_marche' => true, 'objet_de_quete' => true, 'detruit_glyphe' => true]],
            ['nom' => 'Clé de laiton', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'mage_du_miroir', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // ANNEAU DE PUISSANCE DE FESTRAL (*Against the Ogre Horde* p. 35, q. 8 B : « finds Festral's Ring of Power hidden in a
            // hollowed-out book » ; q. 8 : « They do so by throwing Festral's Ring of Power into the Pit »). Objet de quête,
            // comme la clé de laiton : aucun effet sur le héros, il se JETTE dans la Fosse (`regles.receptacle_objets`, lot E2).
            // ORBE BLEUE (*Spirit Queen's Torment* p. 27, q. 11 A : « The first hero to search for treasure finds four blue glowing orbs
            // in the chest. An orb allows the hero to breathe underwater. […] The orbs lose their enchantment once this quest is
            // complete. ») Objet de quête, comme la clé de laiton : aucun prix (⚠ non trouvé), hors marché, retiré du sac en fin de
            // quête ; son seul lecteur est l'apnée d'une quête construite (`Classique\Apnee`).
            ['nom' => 'Orbe bleue', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'spirit_queen', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true, 'respire_sous_l_eau' => true]],
            // FIOLE D'ONGUENT (*Spirit Queen's Torment* p. 31, q. 13 B : « they find four vials of protective unguent in the chest.
            // Each hero may take a vial by moving adjacent to the chest. A vial protects a hero from the next 2 Body Points of
            // damage they would take from a furnace. ») Deux charges par fiole, une par point absorbé (`MoteurCharges` : la pile
            // passe à la fiole suivante) ; aucun prix (⚠ non trouvé), hors marché.
            ['nom' => 'Fiole d\'onguent', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'spirit_queen', 'effet' => ['hors_marche' => true, 'protection_salle_dangereuse' => true, 'charges' => 2]],
            ['nom' => 'Anneau de Puissance de Festral', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'horde_ogre', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // ----- Clés et objets de quête des livrets (lot E3, 2026-11-28) -----
            // Patron de la Clé de laiton : `tresor`, `unique`, `prix_base` 0 (⚠ non trouvé : aucun prix imprimé), hors marché, et
            // `objet_de_quete` quand la clé ne sert qu'à la quête où on la trouve. Aucune de ces lignes ne porte d'effet propre :
            // la porte (`verrou: cle`), la remise (note `objet`), l'usage (`detruire_objet`) et le porteur (`quand.si_porte`) sont
            // des notes de quête, jouées par le vocabulaire fermé existant. Pages : pagination imprimée des livrets.
            //
            // CLÉ DE CRISTAL (*Frozen Horror*, p. 6-7, tuile « Crystal Key » : « Use this magical key to open the door to the Seat
            // of Power Room ») ; le coffre M (p. 33) la donne, la porte F (p. 31) s'ouvre avec elle. Double quête 9-10 (`QueteDouble`,
            // deux moitiés, une seule fin) : la clé passe d'une moitié à l'autre, la purge ne tourne qu'à la fin.
            ['nom' => 'Clé de cristal', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'horreur_des_glaces', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // CLÉ D'ONYX (*Spirit Queen's Torment*, p. 17, note C : « This onyx exit door can only be opened with the onyx key »).
            // Ses deux moitiés (note A : une gargouille vaincue révèle une moitié) sont des objets depuis le lot E4 (`moitie-de-cle-
            // donyx-1` et `-2`, plus bas) : réunies par un héros qui les porte toutes deux, elles deviennent cette clé (note `entree`
            // sur les cases de la porte, `remplacer_objet` + `detruire_objet`, décision écrite dans le contrat).
            ['nom' => "Clé d'onyx", 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'spirit_queen', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // CLÉ DE CUIVRE (*Spirit Queen's Torment*, p. 23, note C : « The Orc gives the heroes the copper key, which they need
            // for the door to area D »). Donnée par une note, elle ouvre la porte D de la même quête.
            ['nom' => 'Clé de cuivre', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'spirit_queen', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // CLÉ D'OR (*Wizards of Morcar*, p. 19, notes C et D : « a gold key that unlocks door D »). Trouvée en fouillant la salle C.
            ['nom' => "Clé d'or", 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'wizards_of_morcar', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // CLÉ D'ARGENT (*Wizards of Morcar*, p. 33, note E : « a coffer which holds a silver key »). Ouvre les portes C, qui
            // s'ouvrent ensemble (note C), à monter par des notes `ouverture_porte`. Le cœur de Brak-Fellorn, dans le même coffre,
            // n'est pas un objet (sa destruction par geste est une mécanique neuve).
            ['nom' => "Clé d'argent", 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'wizards_of_morcar', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // CLÉ EN OS (*The Crypt of Perpetual Darkness*, p. 15, notes E et X : « a skeletal key » dans le coffre de la reine ;
            // la porte X « can only be opened by the skeletal key »).
            ['nom' => 'Clé en os', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'crypte_tenebres', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // CLÉ DE LA VOÛTE (*Jungles of Delthrak*, p. 23, notes D et F : « finds the vault key, which is needed to open the door
            // at F » ; F : « (no action required) »). L'ouverture par simple adjacence n'est pas un `verrou: cle`, qui demande une
            // action : la porte F est un verrou `note`, ouvert par une note `entree` que `si_porte` garde sur la case voisine.
            ['nom' => 'Clé de la voûte', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'jungles_delthrak', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // TROUSSEAU DE CLÉS (*Rise of the Dread Moon*, p. 21, quête 4 : « Each key ring can be used once to unlock a door marked
            // with X ») ; pris aux gardes et aux cultistes vaincus. Usage unique : une note `ouverture_porte` → `detruire_objet`.
            ['nom' => 'Trousseau de clés', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'dread_moon', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // AMULETTE ÉTOILÉE (*Rise of the Dread Moon*, p. 21 : « The amulet can be used in the next quest » ; p. 23, porte D :
            // « Only the star-shaped amulet from the previous quest will open it »). Elle PASSE d'une quête à l'autre : pas de
            // `objet_de_quete`.
            ['nom' => 'Amulette étoilée', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'dread_moon', 'effet' => ['hors_marche' => true]],
            // CHARME LUNAIRE (*Rise of the Dread Moon*, p. 5 : « Heroes collect Lunar Charms as the quests progress » ; p. 25 et 27,
            // les quêtes suivantes en donnent et en réclament). Collecté d'une quête à l'autre : pas de `objet_de_quete`. Son lecteur
            // est `quand.si_porte`, tenu par `NotesDeQuete::conditionRemplie()`.
            ['nom' => 'Charme lunaire', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'dread_moon', 'effet' => ['hors_marche' => true]],
            // LUNARIUM (*Rise of the Dread Moon* p. 16, quête 9 : « a Lunar Charm can be transformed into lunarium at an Alchemist's
            // Bench » ; « a hero must coat themselves with one Lunar Charm's worth of lunarium » pour passer les Mirror Gates).
            // *Mage of the Mirror* p. 4 (« Lunarium Flask ») en donne la même substance, « the only means of opening a mirror entry » :
            // une seule ligne. ⚠ non trouvé : aucun prix imprimé → `prix_base` 0, `hors_marche`, rareté `unique`. Pas de
            // `objet_de_quete` : le livret ne dit pas qu'il quitte le sac. Lecteurs : `quand.si_porte` / `gestes[].si_porte`, et le
            // passage `regles.passages[].si_porte` du miroir (`Classique\PassagesDUnPas`).
            ['nom' => 'Lunarium', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'dread_moon', 'effet' => ['hors_marche' => true]],
            // CARTE DE GLORDRIN (*First Light*, quête 4, note G, page 17 : « You find a secret compartment in the desk. Within is the
            // Map of Glordrin »). La quête 5 la fait servir (page 19 : « The architect's chart will lead you straight to the secret
            // doors ») : elle traverse la quête, donc pas de `objet_de_quete`. Sa note de la quête 5 n'est pas relue (texte OCR).
            ['nom' => 'Carte de Glordrin', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'first_light', 'effet' => ['hors_marche' => true]],
            // ----- Objets des livrets, lot E4 (2026-11-28) : la mécanique neuve et le geste qui exige l'objet porté -----
            // Aucun prix imprimé pour ces pièces (⚠ non trouvé) : `prix_base` 0, `hors_marche`, rareté `unique`. Une exception
            // NOMMÉE de `CartesSourcesTest` pour les trois qui sont des armures ou des consommables sans carte d'armurerie.
            //
            // COTTE DE MAILLES ELFIQUE (*Mage of the Mirror* F7539 p. 8, récompense de la quête 1 : « a set of magical elven chain
            // mail armor. This armor gives the Elf two extra Defend dice. It may be combined with a helmet and shield. »). Emplacement
            // « armure » : elle occupe le corps, comme la cotte ordinaire — le texte ne nomme que le casque et le bouclier, qui ont
            // leur propre emplacement, et ne la cumule avec aucune autre armure de corps. Tag `armure_elfe`, que la seule classe Elfe
            // possède. `metallique` : « chain mail », comme la cotte de base.
            ['nom' => 'Cotte de mailles elfique', 'categorie' => 'armure', 'rarete' => 'unique', 'metallique' => true, 'prix_base' => 0,
                'emplacement' => 'armure', 'tag_equipement' => 'armure_elfe', 'boite' => 'mage_du_miroir',
                'effet' => ['des_defense' => 2, 'hors_marche' => true]],
            // TOME DU SORCIER (*Prophecy of Telor* G0052 p. 6, quête 3, note D : « The first player to search for treasure finds a
            // sorcerer's tome. One spellcaster may read it and regain all their spells for this quest. »). Un consommable lu UNE fois
            // par un lanceur : `restaure_sorts: true` = TOUS les sorts épuisés (Parchemin de Sorts, `MotsClesEquipement`). Le tag
            // `livre_lanceur` est celui des cinq classes qui lancent (`MoteurSorts::LANCEURS`) ; un autre héros ne le reçoit pas
            // (`MoteurPotions::boire()`, garde de classe). Elle ne sert que cette quête : `objet_de_quete`.
            ['nom' => 'Tome du sorcier', 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'consommable',
                'tag_equipement' => 'livre_lanceur', 'boite' => 'prophecy_telor',
                'effet' => ['restaure_sorts' => true, 'cible' => 'heros_adjacent', 'hors_marche' => true, 'objet_de_quete' => true]],
            // HUILE D'IMMUNITÉ À L'ACIDE (*Crypt of Perpetual Darkness* G1798 p. 13, quête 10, salle A : « an oil of acid immunity which
            // allows one hero to avoid the effects of acid damage for an entire quest »). Un héros la boit ; la protection dure TOUTE
            // la quête (`duree: fin_de_quete`, `DureeEffet::FIN_DE_QUETE`) : elle ne se rompt pas au premier coup absorbé comme la
            // Potion de résistance au feu. Elle tombe au dénouement ou au départ de la quête suivante.
            ['nom' => "Huile d'immunité à l'acide", 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'consommable',
                'boite' => 'crypte_tenebres',
                'effet' => ['immunite_degat' => 'acide', 'duree' => 'fin_de_quete', 'condition_appliquee' => "Insensible à l'acide",
                    'cible' => 'heros_adjacent', 'hors_marche' => true, 'objet_de_quete' => true]],
            // MOITIÉS DE CLÉ D'ONYX (*Spirit Queen's Torment* G0053 p. 17, quête 6, note A : « Each of the squares marked A contains one
            // inanimate Gargoyle […] When defeated, the stone rubble reveals half of an onyx key. The two halves fit together and open
            // the locked exit door at C. »). Une gargouille vaincue révèle une moitié ; les deux réunies deviennent la Clé d'onyx.
            // Décrites à l'identique dans le livret : numérotées (1) et (2) ici, sans autre nom. Objets de quête.
            ['nom' => "Moitié de clé d'onyx (1)", 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'spirit_queen', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            ['nom' => "Moitié de clé d'onyx (2)", 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'spirit_queen', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // LYS NETHERBLOOM (*Jungles of Delthrak* F9907 p. 39, quête 14, voie B : « Only after the great beast is defeated may the
            // heroes touch the netherbloom lily to its heartseed and destroy it. »). Objet de quête, sans effet propre : c'est le geste
            // (`quete.gestes`, `si_porte`) qui le fait servir, une fois le Scion vaincu.
            ['nom' => 'Lys netherbloom', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'jungles_delthrak', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // ANNEAU DU SERMENT (*Wizards of Morcar* G1504 p. 19 : « You escape to the basement floor of the guild […] Find Ragnar. Show
            // him this. Remind him he is oath-sworn to the King. »). Mentor le remet après cette évasion ; il se montre à Ragnar depuis
            // une case voisine (quête 2, note D). Le point exact où la note le remet se lit sur la page (décision de la note, pas du
            // catalogue).
            ['nom' => 'Anneau du serment', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'wizards_of_morcar', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            // CŒUR DE BRAK-FELLORN (*Wizards of Morcar* G1504 p. 33, quêtes 7 et 8, note E : « a coffer which holds a silver key and the
            // beating heart of Brak-Fellorn. A hero adjacent to the chest can take an action to destroy the heart. »). Le fouilleur le
            // prend ; c'est un héros qui le PORTE, au contact du coffre, qui le détruit (décision écrite : le texte ne dit pas qui le
            // porte, et le moteur ne connaît que les objets portés). Objet de quête.
            ['nom' => 'Cœur de Brak-Fellorn', 'categorie' => 'tresor', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'sac',
                'boite' => 'wizards_of_morcar', 'effet' => ['hors_marche' => true, 'objet_de_quete' => true]],
            ['nom' => 'Potion de soin mineur', 'categorie' => 'consommable', 'prix_base' => 200, 'emplacement' => 'consommable',
                'effet' => ['soin_pv_body' => 2, 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de vitesse', 'categorie' => 'consommable', 'prix_base' => 200, 'emplacement' => 'consommable',
                // « next movement » : `prochain_deplacement` (errata 2021 B4).
                'effet' => ['deplacement_multiplie' => 2, 'duree' => 'prochain_deplacement', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de force glaciale', 'categorie' => 'consommable', 'prix_base' => 200, 'emplacement' => 'consommable', 'tag_equipement' => 'potion_barbare',
                'effet' => ['multiplicateur_degats' => 2, 'duree' => 'prochaine_attaque', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent']],
            ['nom' => 'Antidote au venin', 'categorie' => 'consommable', 'prix_base' => 300, 'emplacement' => 'consommable',
                // ⚠ « caused by poison needles or poison darts only » n'est PAS
                // portable : la source d'un dégât n'est mémorisée nulle part sur
                // le héros. Même forme que la Plume anti-poison (doc 16 §10).
                'effet' => ['retire_condition' => 'Empoisonné', 'soin_source' => 'poison', 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de peau de givre', 'categorie' => 'consommable', 'prix_base' => 300, 'emplacement' => 'consommable', 'tag_equipement' => 'potion_barbare',
                'effet' => ['bonus_des_defense' => 2, 'duree' => 'plus_de_monstre_en_vue', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de magie', 'categorie' => 'consommable', 'prix_base' => 400, 'emplacement' => 'consommable',
                'effet' => ['restaure_sorts' => 3, 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de rappel', 'categorie' => 'consommable', 'prix_base' => 400, 'emplacement' => 'consommable', 'tag_equipement' => 'potion_elfe',
                'effet' => ['restaure_sorts' => 1, 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de rage guerrière', 'categorie' => 'consommable', 'prix_base' => 400, 'emplacement' => 'consommable', 'tag_equipement' => 'potion_barbare',
                // « 2 attacks per turn as long as there are monsters in sight » :
                // le drapeau se pose ici, et `rythmerBuffsDeVue()` le RÉARME à
                // chaque début de tour tant qu'un ennemi est en vue.
                'effet' => ['attaque_supplementaire' => true, 'duree' => 'plus_de_monstre_en_vue', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent']],
            // Guérison et Régénération sont mécaniquement IDENTIQUES chez nous
            // (1d6 plafonné au maximum, même prix) : c'est le texte des deux
            // cartes, l'une disant « roll 1 red die », l'autre « up to 6 lost
            // Body Points. Roll 1 red die ». On les sème quand même toutes les
            // deux, et on le dit (doc 16 §10).
            ['nom' => 'Potion de guérison', 'categorie' => 'consommable', 'prix_base' => 500, 'emplacement' => 'consommable',
                'effet' => ['soin_pv_body_de' => 6, 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de régénération', 'categorie' => 'consommable', 'prix_base' => 500, 'emplacement' => 'consommable',
                'effet' => ['soin_pv_body_de' => 6, 'cible' => 'heros_adjacent']],
            // 300 et non 500 : réimpression *Rise of the Dread Moon* (Alchemy),
            // retenue par René le 2026-10-01 — doc 16 §2.1bis, errata 2021 C3.
            ['nom' => 'Potion de restauration', 'categorie' => 'consommable', 'prix_base' => 300, 'emplacement' => 'consommable',
                'effet' => ['soin_pv_body' => 1, 'soin_pv_mind' => 1, 'cible' => 'heros_adjacent']],
            // Explicitement citée par René comme exemple de ce qui « a du
            // sens » donnée à un voisin — Elfe seulement, comme Rappel.
            ['nom' => 'Potion de vision', 'categorie' => 'consommable', 'prix_base' => 500, 'emplacement' => 'consommable', 'tag_equipement' => 'potion_elfe',
                'effet' => ['revele_pieges_et_portes_en_vue' => true, 'duree' => 'premier_degat_subi', 'condition_appliquee' => 'Clairvoyance', 'cible' => 'heros_adjacent']],
            // POTION DE VITESSE ELFIQUE (F7539 p. 2 ; q. 9 C, q. 10 I) : « move up to 12 squares per turn instead of rolling
            // the red dice. The Elf also gets two attacks per turn. These effects end as soon as the Elf suffers at least 1 Body
            // Point of damage. » Le déplacement fixe d'un BUFF (`MenuMoteur`, `MoteurSorts::valeurBuff()`), la seconde attaque
            // réarmée à chaque tour (`MoteurSorts::rythmerBuffsDeVue()`), la fin au premier dégât (`premier_degat_subi`).
            ['nom' => 'Potion de vitesse elfique', 'categorie' => 'consommable', 'prix_base' => 500, 'emplacement' => 'consommable', 'tag_equipement' => 'potion_elfe',
                'effet' => ['deplacement_fixe' => 12, 'attaque_supplementaire' => true, 'duree' => 'premier_degat_subi', 'condition_appliquee' => 'Renforcé', 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de restauration supérieure', 'categorie' => 'consommable', 'prix_base' => 800, 'emplacement' => 'consommable',
                // « restores any hero's Body and Mind Points to the level they
                // were at when the hero started the Quest » = au MAXIMUM chez
                // nous. « This potion may also be used to cure a hero who has
                // been turned into a werewolf » (F7539 p. 2) : la malédiction du
                // loup-garou, retirée par le même lecteur que l'Antidote.
                'effet' => ['restaure_jauges_depart' => true, 'retire_condition' => 'Malédiction du loup-garou', 'cible' => 'heros_adjacent']],
            // Potion d'aconit — « Wolfsbane Potion » (F7539 p. 14, quête 7 : « The first hero to search for treasure in
            // this room finds two wolfsbane potions », salle E). Carte transcrite (`reference/18` §Mage of the Mirror) : « This potion may
            // be used by any hero suffering from the werewolf's curse. It cures the hero. The potion may be used
            // only once. Do not return this card to the deck. » Aucun prix imprimé sur la carte : `prix_base` 0
            // et rareté `unique`, comme la Fiole de soin — on la TROUVE, on ne l'achète pas (⚠ non trouvé : aucun
            // prix sourcé, donc aucun prix inventé). Son remède est `retire_condition`, le lecteur de l'Antidote.
            ['nom' => "Potion d'aconit", 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 0,
                'emplacement' => 'consommable', 'boite' => 'mage_du_miroir',
                'effet' => ['retire_condition' => 'Malédiction du loup-garou', 'cible' => 'heros_adjacent']],

            // ===== Wizards of Morcar (« Boutique de l'Alchimiste », doc 18
            // §3, lot F, 2026-10-06) : trois potions VENDUES, prix et texte de
            // carte. `boite: 'wizards_of_morcar'` les réserve au thème
            // (`DeckFouille::choisirArtefact()` lit déjà cette colonne pour
            // les artefacts). Le marché, lui, ne filtre PAS son étal par
            // `boite` (René, 2026-10-09 : « tout vendre partout ») : ces trois
            // potions sont en rayon dans TOUTE campagne, par décision.
            ['nom' => 'Potion de résistance au feu', 'categorie' => 'consommable', 'prix_base' => 300, 'emplacement' => 'consommable', 'boite' => 'wizards_of_morcar',
                // « completely unaffected by the next magical fire attack,
                // spell, or trap ». Même clé que l'Anneau de Feu
                // (`immunite_degat`), portée par un BUFF plutôt qu'une pièce à
                // charges — `MoteurSorts::absorbeDegat()` lit les deux.
                'effet' => ['immunite_degat' => 'feu', 'duree' => 'premier_degat_subi',
                    'condition_appliquee' => 'Insensible au feu', 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de prédisposition magique', 'categorie' => 'consommable', 'prix_base' => 400, 'emplacement' => 'consommable', 'boite' => 'wizards_of_morcar',
                // « cast 2 known spells instead of 1 during this turn » —
                // TROISIÈME source de `second_sort_par_tour`, au même titre
                // que Réserve arcanique (nœud) et la Baguette de Rappel.
                'effet' => ['second_sort_par_tour' => true, 'duree' => 'ce_tour',
                    'condition_appliquee' => 'Esprit vif', 'cible' => 'heros_adjacent']],
            ['nom' => 'Potion de résistance à la magie', 'categorie' => 'consommable', 'prix_base' => 300, 'emplacement' => 'consommable', 'boite' => 'wizards_of_morcar',
                // « ignore the effects of the next damaging spell cast on
                // them ». Nouvelle clé (`annule_prochain_sort_degats`) : voir
                // sa note au vocabulaire — `immunite_degat` exige une NATURE
                // de dégât, cette carte-ci n'en nomme aucune.
                'effet' => ['annule_prochain_sort_degats' => true, 'duree' => 'premier_degat_subi',
                    'condition_appliquee' => 'Résistance arcanique', 'cible' => 'heros_adjacent']],

            // ===== Wizards of Morcar — cartes de TRÉSOR (doc 18 §8, lot F,
            // 2026-10-06) : deux potions qui n'ont PAS de carte de boutique —
            // elles ne viennent QUE du deck de fouille (`DeckFouille::cartesMorcar()`),
            // comme la Fiole de soin. `rarete: 'unique'` les exclut du marché
            // (`PhaseMarche::ouvrir()` : « ->where('rarete', '!=', 'unique') »)
            // sans dépendre du gap de `boite` nommé plus haut.
            ['nom' => 'Potion d\'alchimie', 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'consommable', 'boite' => 'wizards_of_morcar',
                // « Potion of Alchemy » — « discard one piece of equipment to
                // gain 100 gold coins ». Choix de LA pièce défaussée non
                // exposé au joueur (pas de paramètre d'API) : voir
                // `MoteurPotions::boire()`.
                'effet' => ['transmute_equipement_en_or' => 100]],
            // « Potion of Charm » (doc 18 §8, carte relue à l'image 2026-10-08) :
            // « Drink this potion between quests when you want to hire
            // Mercenaries. You may hire up to three Mercenaries for 25 gold
            // coins each less than normal. » Boite AU HUB seulement
            // (`MotsClesEquipement::CLES_AU_HUB`) ; son rabais devient un état
            // durable sur le héros (`MoteurPotions::boire()`), consommé un par
            // recrutement (`MercenaireController::recruter()`).
            ['nom' => 'Potion de charme', 'categorie' => 'consommable', 'rarete' => 'unique', 'prix_base' => 0, 'emplacement' => 'consommable', 'boite' => 'wizards_of_morcar',
                'effet' => ['rabais_recrutement_mercenaire' => 25, 'recrutements_a_rabais' => 3]],

            // ===== JUNGLES OF DELTHRAK — « Alchemist's Shop » (livret F9907 p. 2,
            // relu sur le rendu PNG, 2026-10-09) : QUATRE potions vendues, prix
            // et texte de carte. *Potion of Healing* (500 po, « roll 1 red die
            // and restore that number of Body Points ») EXISTE DÉJÀ — c'est la
            // Potion de guérison du paquet officiel, même prix, même effet
            // (1d6) : pas de doublon. `boite: 'jungles_delthrak'` les réserve au
            // thème — l'étal les filtre (`PhaseMarche::ouvrir()`).
            //
            // « Drink this potion to remove paralysis caused by venomous
            // creatures. » — la condition *Envenimé* est la paralysie du venin
            // (`MoteurDread::appliquerVenin()`), `retire_condition` existe.
            ['nom' => 'Potion de sang de serpent', 'categorie' => 'consommable', 'prix_base' => 50, 'emplacement' => 'consommable', 'boite' => 'jungles_delthrak',
                'effet' => ['retire_condition' => 'Envenimé', 'cible' => 'heros_adjacent']],
            // « Drink this potion to recover any 1 hero spell or skill you have
            // used. A hero may only use one of these potions per quest. » Le
            // choix du sort n'est pas exposé (même parti que la Potion de
            // rappel) : le premier épuisé, à défaut la première compétence
            // dépensée. `cible: soi` — « you » —, la fenêtre « par héros et par
            // quête » vit sur le buveur.
            ['nom' => 'Potion de sagesse ancienne', 'categorie' => 'consommable', 'prix_base' => 400, 'emplacement' => 'consommable', 'boite' => 'jungles_delthrak',
                'effet' => ['recupere_sort_ou_competence' => true, 'une_par_quete' => true, 'cible' => 'soi']],
            // « Drink this potion to move unaffected through squares containing
            // revealed pit traps, hindering terrain, furniture, and monsters.
            // This potion's effects end if you suffer any amount of damage. »
            ['nom' => 'Élixir de pas d\'araignée', 'categorie' => 'consommable', 'prix_base' => 100, 'emplacement' => 'consommable', 'boite' => 'jungles_delthrak',
                'effet' => ['franchit_mobilier' => true, 'ignore_terrain_entravant' => true, 'franchit_figures' => true,
                    'franchit_fosses_revelees' => true, 'duree' => 'premier_degat_subi',
                    'condition_appliquee' => "Pas d'araignée", 'cible' => 'heros_adjacent']],
        ];

        foreach ($objets as $objet) {
            // ⚠ La RARETÉ se déduit du PRIX (`RareteButin::pourPrix()`) pour tout
            // ce qui n'en déclare pas — armes, armures, outils, consommables.
            // Elle était posée à la main et avait dérivé sans que rien ne le
            // voie : Hachette 200 po « commune » quand Baguette 125 était « peu
            // commune », Cotte de mailles 500 « rare » et Brassards 550 non.
            //
            // Gardent leur rareté DÉCLARÉE : les artefacts (`unique`, qui n'est
            // pas une bande de prix mais un statut) et les parchemins, dont la
            // rareté vient de la difficulté du sort — un meilleur signal que
            // leur prix, qui n'en est que le reflet.
            $objet['rarete'] ??= RareteButin::pourPrix((int) $objet['prix_base']);

            Objet::updateOrCreate(['nom' => $objet['nom']], $objet);
        }

        // ----- Parchemins : un par sort, rareté selon la difficulté (doc 02 §6-7) -----
        // ⚠ Le `prix_base` ci-dessous n'est plus une transaction (hors marché, 2026-10-16) :
        // il n'alimente plus l'étal, ni la revente, ni le butin (la rareté est déclarée ici,
        // pas déduite du prix). Il reste pour l'affichage du guide, en attendant une décision.
        $bareme = [
            1 => ['rarete' => 'commun', 'prix_base' => 100],
            2 => ['rarete' => 'peu_commun', 'prix_base' => 200],
            3 => ['rarete' => 'rare', 'prix_base' => 350],
        ];

        // `boite` : un parchemin dont la CARTE appartient à une boîte d'extension ne sort du butin que sous son thème,
        // comme les artefacts de cette boîte (René, 2026-11-13). La source est le registre (`config/cartes.php`,
        // section `parchemins`, clé `paquet`), jamais une seconde liste : `boitesDesParchemins()`.
        $boitesDesParchemins = self::boitesDesParchemins();

        foreach (Sort::all() as $sort) {
            $palier = $bareme[$sort->difficulte_parchemin];

            Objet::updateOrCreate(
                ['nom' => "Parchemin : {$sort->nom}"],
                [
                    'categorie' => 'parchemin',
                    'rarete' => $palier['rarete'],
                    'prix_base' => $palier['prix_base'],
                    'emplacement' => 'consommable',
                    'boite' => $boitesDesParchemins[$sort->nom] ?? null,
                    'effet' => [
                        'sort_id' => $sort->id,
                        'sort_nom' => $sort->nom,
                        'difficulte_non_lanceur' => $sort->difficulte_parchemin,
                    ],
                ],
            );
        }

        // ----- Parchemins MODIFIÉS de Prophecy of Telor (2026-10-29, plan des restes lot B) -----
        // G0052 PDF 15, quête 11 note D : « one Heal Body spell scroll that seems to have been
        // modified by a high mage, allowing it to be cast three times before the scroll crumbles
        // to dust » ; note F : « one Lightning Bolt spell scroll, modified to be cast three times
        // before the scroll crumbles to dust » ; PDF 17, quête 13 note D : « one Water of Healing
        // spell scroll that has been modified to be cast twice before crumbling to dust ».
        // `charges` = le compte du livret, lu par `MoteurCharges` via `MoteurSorts::consommerParchemin()`.
        // `boite` : ils ne sortent du butin que sous le thème Telor (René, B1) ; `rare` (René, B1).
        // `prix_base` 0 : le livret ne donne aucun prix, et un parchemin est hors marché.
        foreach (['Soin du Corps' => 3, 'Éclair' => 3, 'Eau de Guérison' => 2] as $nomSort => $usages) {
            $sort = Sort::where('nom', $nomSort)->first();

            if ($sort === null) {
                continue;
            }

            Objet::updateOrCreate(
                ['nom' => "Parchemin modifié : {$sort->nom}"],
                [
                    'categorie' => 'parchemin',
                    'rarete' => 'rare',
                    'prix_base' => 0,
                    'emplacement' => 'consommable',
                    'boite' => 'prophecy_telor',
                    'effet' => [
                        'sort_id' => $sort->id,
                        'sort_nom' => $sort->nom,
                        'difficulte_non_lanceur' => $sort->difficulte_parchemin,
                        'charges' => $usages,
                    ],
                ],
            );
        }
    }

    /**
     * Le `paquet` d'une carte du registre → la `boite` du thème qui la porte. Seuls les paquets d'une boîte d'extension
     * y figurent ; un paquet absent (le jeu de base, *artifacts_part2*) laisse le parchemin tirable partout.
     */
    public const BOITE_DU_PAQUET = [
        'Frozen Horror' => 'horreur_des_glaces',
        'Mage of the Mirror' => 'mage_du_miroir',
    ];

    /**
     * Nom du sort → boîte de son parchemin, lu sur le registre des cartes (`parchemins`, entrées à `sort` et `paquet`).
     *
     * @return array<string, string>
     */
    public static function boitesDesParchemins(): array
    {
        $boites = [];

        foreach (config('cartes.parchemins.cartes', []) as $carte) {
            $boite = self::BOITE_DU_PAQUET[$carte['paquet'] ?? ''] ?? null;

            if ($boite !== null && isset($carte['sort'])) {
                $boites[$carte['sort']] = $boite;
            }
        }

        return $boites;
    }
}
