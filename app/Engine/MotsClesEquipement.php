<?php

declare(strict_types=1);

namespace App\Engine;

/**
 * Vocabulaire d'`objets.effet` — ce qu'une carte d'équipement du plateau
 * devient une fois convertie en données.
 *
 * Troisième vocabulaire du moteur, après `DureeEffet` (quand un buff s'arrête)
 * et `MotsClesSort` (cible / résistance). Même raison d'être : au plateau, une
 * carte d'équipement dit son effet en toutes lettres — « This weapon allows you
 * to attack diagonally », « You may not use a shield when using the battle
 * axe ». Chez nous cet effet est une **donnée**, donc chaque phrase de carte
 * doit se traduire par un mot déclaré, câblé, documenté. Sans quoi le catalogue
 * promet une règle que le moteur n'applique pas.
 *
 * Le projet a déjà dû retirer `attaque_second_rang` (mécanisme inexistant au
 * plateau) et `ligne_de_vue` (doublon sans lecteur) pour cette raison, et le
 * `jetable` de la dague est resté DEUX ANS purement décoratif. Ce fichier est
 * ce qui rend ces oublis visibles : `ObjetsFonctionnelsTest` refuse toute clé
 * de catalogue qui n'y figure pas.
 *
 * Conversion carte par carte : `reference/16_armurerie.md` §2.2.
 * Référence des mots-clés : `reference/19_mots_cles_effets.md` §9.
 */
final class MotsClesEquipement
{
    // ------------------------------------------------------------- STATISTIQUES

    /**
     * Dés d'attaque de l'arme. **REMPLACE** la valeur du porteur (doc 03 §8 :
     * l'attaque vient de l'arme, comme au plateau) — à mains nues 1 dé.
     * Lecteur : `Partie\Equipement::recalculerCombat()`.
     */
    public const DES_ATTAQUE = 'des_attaque';

    /**
     * Dés de défense de la pièce. **S'AJOUTE** aux 2 dés communs aux quatre
     * classes (LR p. 21). Lecteur : `Partie\Equipement::recalculerCombat()`.
     */
    public const DES_DEFENSE = 'des_defense';

    // ------------------------------------------------------- PORTÉE & CIBLAGE

    /**
     * Arme longue : le contact inclut les **diagonales** — « Some long weapons,
     * like the staff and the longsword, allow you to attack diagonally » (LR
     * p. 14). Asymétrique par construction : le monstre, lui, ne riposte jamais
     * en diagonale, le livret qualifiant cette case de « safe ».
     * Lecteurs : `MenuMoteur`, `ResolveurTour::resoudreAttaque()`.
     */
    public const ATTAQUE_DIAGONALE = 'attaque_diagonale';

    /**
     * Portée de l'arme : `contact` (défaut, clé absente) ou `distance`.
     * `distance` déclenche à lui seul le contrôle de ligne de vue — inutile de
     * doubler avec une clé `ligne_de_vue`, qui a justement été retirée.
     * Lecteurs : `MenuMoteur`, `ResolveurTour::resoudreAttaque()`.
     */
    public const PORTEE = 'portee';

    public const PORTEE_CONTACT = 'contact';

    public const PORTEE_DISTANCE = 'distance';

    /**
     * Arme à distance inutilisable si un ennemi est **au contact** (arbalète).
     * ⚠ Règle **de nous**, pas du livret : rien n'interdit officiellement le tir
     * à bout portant (reference/16 §10). Lecteur : `ResolveurTour`.
     */
    public const INUTILISABLE_ADJACENT = 'inutilisable_adjacent';

    /**
     * L'arme peut être **lancée** sur une cible en ligne de vue, puis elle est
     * **détruite** (`consommerArmeLancee()`).
     * ⚠ La destruction est **de nous** : la dague officielle est groupée avec
     * l'arbalète comme arme à distance permanente (LR p. 14, reference/16 §10).
     * Lecteurs : `MenuMoteur` (option `lancer`), `ResolveurTour`.
     */
    public const JETABLE = 'jetable';

    // ------------------------------------------------------------------ MAINS

    /**
     * Arme à deux mains : interdit le bouclier — « You may not use a shield
     * when using the battle axe » (carte Battle Axe), devenu le label « Both
     * Hands » sur les cartes récentes.
     *
     * **Orthogonal au `tag_equipement`** : ce mot dit « pas de bouclier avec »,
     * le tag dit « qui a le droit d'en porter ». Le Bâton est `deux_mains` ET
     * `arme_legere`, donc jouable par le magicien.
     * Lecteur : `Partie\Equipement::verifierMains()`.
     */
    public const DEUX_MAINS = 'deux_mains';

    /**
     * La pièce EST un bouclier : refuse de cohabiter avec `deux_mains`.
     * Lecteur : `Partie\Equipement::verifierMains()`.
     */
    public const INCOMPATIBLE_DEUX_MAINS = 'incompatible_deux_mains';

    // ------------------------------------------------------------ DÉPLACEMENT

    /**
     * Encombrement de l'armure lourde, **en cases** retranchées du déplacement
     * du tour — le porteur avance de sa BASE SEULE, le d6 ne compte pas
     * (René, 2026-09-24, sur la carte OFFICIELLE 2021 : *Plate Mail*, « +2 dés
     * de défense, mais 1 seul dé rouge de mouvement »). Corroboré en creux par
     * *Borin's Armor* : « unlike normal plate mail, this […] does not slow
     * down its wearer » (LR p. 7) dit qu'une armure de plates ordinaire, elle,
     * ralentit.
     *
     * ⚠ REMPLACE `malus_deplacement` (retiré du vocabulaire, plus aucun objet
     * ni amélioration de Forge ne le porte) : cette clé CHIFFRÉE (`−2 cases`)
     * sortait de la conversion FAN Sjeng (`reference/16_armurerie.md` §2.2,
     * « historique »), jamais de la carte officielle. Au plateau un héros
     * lance DEUX dés de mouvement et la Plate Mail lui en retire UN ; chez
     * nous (base de classe + UN SEUL d6, écart assumé du projet), retirer un
     * dé retire LE SEUL dé — d'où un booléen, pas un chiffre. Le dé est quand
     * même LANCÉ : la manette et la table le montrent tomber, puis le rayent
     * d'un ✕, avec le nom de la pièce qui l'annule.
     * Lecteur : `Partie\Equipement::deDeplacementAnnule()`, le même point de
     * passage que lisent déjà `MenuMoteur::deplacementDuTour()` ET
     * `ResolveurTour::resoudreDeplacement()`.
     */
    public const DEPLACEMENT_SANS_D6 = 'deplacement_sans_d6';

    /**
     * Cases de déplacement en PLUS, en PERMANENCE tant que la pièce est
     * portée — « Raquettes de Vitesse / Snowshoes of Speed : +2 cases de
     * déplacement (…), utilisables seulement dans les quêtes glacées »
     * (Frozen Horror, `config/cartes.php`).
     *
     * ⚠ Homonyme ÉVITÉ à dessein de `bonus_deplacement` (Potion de dextérité) :
     * cette clé-LÀ pose un BUFF TEMPORAIRE lu par `MoteurSorts::bonusDes()`
     * (`ResolveurTour::pointsDeplacement()`) — un jet de plus, une fois. Celle-ci
     * modifie le SOCLE avant le jet, en continu — la carte de la Plate Mail
     * (`DEPLACEMENT_SANS_D6`) et celle des Raquettes ne se confondent pas non
     * plus : l'une annule le dé, l'autre ajoute des cases fixes au socle.
     *
     * « Région gelée » n'est sourcée nulle part au-delà du nom : le thème de
     * boîte FIGÉ du groupe (`groupes.theme_bestiaire`,
     * `DemarreurQuete::themeBestiaireDuGroupe()`) est la plus proche notion de
     * « région » que le moteur connaisse — arbitrage écrit faute de source qui
     * tranche plus finement (une case de terrain ne suffirait pas : Glace
     * glissante elle-même n'est jamais posée hors d'une quête `horreur_des_glaces`,
     * `TerrainSeeder::boite`).
     * Lecteur : `Partie\Equipement::bonusDeplacementActif()`, consulté par
     * `MenuMoteur::deplacementDuTour()` ET `ResolveurTour::resoudreDeplacement()`
     * — jamais l'un sans l'autre, sous peine que le menu propose une portée que
     * le résolveur refuse.
     */
    public const BONUS_DEPLACEMENT_PORTE = 'bonus_deplacement_porte';

    /**
     * Annule l'effet de la Glace glissante (Slippery Ice) au contact — même
     * carte que `BONUS_DEPLACEMENT_PORTE`, seconde clause : « et annule la
     * glace glissante » (`config/cartes.php`). ⚠ NE couvre QUE la tuile nommée
     * « Glace glissante » : la Glissière de glace (Ice Slide) est une tuile
     * DISTINCTE que la carte ne nomme pas — l'étendre à elle aurait inventé une
     * immunité que rien ne source.
     * Lecteur : `ResolveurTour::tronquerSurGlace()`.
     */
    public const ANNULE_GLACE_GLISSANTE = 'annule_glace_glissante';

    /**
     * VOIR DANS LE NOIR — *Crown of Shadows* (G1798 p. 27) : « allows you to see normally in darkness, both magical and
     * nonmagical ». Lève, pour son porteur, le malus de l'OBSCURITÉ MAGIQUE d'une quête construite (mode classique, lot
     * K6 : « Any hero who cannot see in magical darkness has -2 combat dice the first and second time they attack »).
     * Lecteur : `Classique\ObscuriteMagique::malus()`, par `Equipement::voitDansLeNoir()`.
     */
    public const VISION_NOCTURNE = 'vision_nocturne';

    /**
     * Déplacement FIXE, qui REMPLACE le calcul base+1d6 en entier — « fixes
     * your movement at 8 spaces instead of rolling the dice » (*Drakehide
     * Cuirass*, Wizards of Morcar, doc 18). À la différence de
     * `BONUS_DEPLACEMENT_PORTE` (qui s'ADDITIONNE au socle avant le jet) ou de
     * `DEPLACEMENT_SANS_D6` (qui annule le dé mais garde la base DE CLASSE),
     * cette clé ignore base, dé, Bottes elfiques et menace : le total vaut
     * littéralement cette valeur, point.
     * Lecteur : `MenuMoteur::deplacementDuTour()` — SEUL point de passage qui
     * calcule ET PERSISTE le déplacement du tour (`etat.deplacement_tour`),
     * lu ensuite partout ailleurs : rien d'autre n'a besoin de connaître cette
     * clé.
     */
    public const DEPLACEMENT_FIXE = 'deplacement_fixe';

    // ------------------------------------------------------- ARTEFACTS D'ARME

    /**
     * Dégâts GARANTIS : l'attaque ne passe par aucun dé et la cible ne défend
     * pas — « This weapon always inflicts one Body Point of damage » (Dague de
     * jet magique). Seule clé du jeu qui court-circuite `Engine\Combat`.
     * Lecteur : `ResolveurTour::resoudreAttaque()` via `ResultatAttaque::sansJet()`.
     */
    public const DEGATS_FIXES = 'degats_fixes';

    /**
     * Dés d'attaque opposés à des créatures NOMMÉES : `{noms: […], des: N}`.
     * « Spirit Blade allows you to roll three combat dice in attack OR four
     * dice against undead creatures such as Skeletons, Zombies and Mummies. »
     *
     * La valeur REMPLACE celle de l'arme (le « OR » de la carte), elle ne s'y
     * ajoute pas. Le test porte sur `monstres.nom_base` — le nom de catalogue,
     * pas le nom habillé par l'IA, qui change à chaque quête.
     * Lecteur : `ResolveurTour::desArmeContre()`.
     */
    public const DES_ATTAQUE_CONTRE = 'des_attaque_contre';

    /**
     * Liste de `nom_base` contre lesquels l'arme accorde une SECONDE attaque ce
     * tour — « You may attack TWICE if you are fighting Orcs » (Fléau des
     * Orques). Réutilise `etat.attaque_supplementaire`, le créneau de la Potion
     * d'héroïsme : deux mécanismes se seraient cumulés sans le vouloir.
     * Lecteur : `ResolveurTour::accorderSecondeAttaque()`.
     */
    public const ATTAQUE_DOUBLE_CONTRE = 'attaque_double_contre';

    // --------------------------------------------------- AMÉLIORATIONS DE FORGE
    //
    // Les quatre mots-clés suivants ne viennent JAMAIS de `objets.effet` : ils
    // vivent sur `forge_ameliorations.effet` (le catalogue de la Forge du Nain,
    // doc 04 §4) et, une fois posés, sur `inventaire.ameliorations[0].effet` —
    // l'EXEMPLAIRE forgé, jamais la classe d'objet (`Partie\Forge::appliquer()`
    // refuse une seconde amélioration sur la même pièce). Même vocabulaire
    // fermé que le reste de ce fichier : une carte de Forge dit son effet en
    // une phrase, ce fichier la traduit en clé déclarée, lue, testée.
    // Lecteur commun aux quatre : `Partie\Equipement::effetForge()`.

    /**
     * Perforante (250 or, arme) : « Annule 1 bouclier de la défense de la
     * cible » (reference/04_market.md). Appliqué APRÈS le jet, sur les
     * boucliers RÉELLEMENT obtenus — pas un dé de défense en moins avant de
     * lancer (`IGNORE_DEFENSE_MONSTRE`), qui n'a ni la même variance ni le
     * même moment de calcul. Aucune cadence : chaque attaque avec cette arme
     * en profite.
     * Lecteur : `Engine\ResultatAttaque::avecBouclierAnnule()`, appelé par
     * `Partie\ResolveurTour::frapper()` (le seul cœur de frappe).
     */
    public const ANNULE_BOUCLIERS_DEFENSE = 'annule_boucliers_defense';

    /**
     * Cruelle (120 or, arme) : « Relance 1 dé d'attaque raté, 1×/combat »
     * (reference/04_market.md). S'accompagne toujours de {@see self::FREQUENCE}
     * `une_fois_par_combat` — un TROISIÈME rythme, ni la quête ni le tour :
     * arbitrage de René (2026-09-19), sur le principe déjà câblé pour le
     * Moine (« si aucun monstre n'est présent dans les zones dévoilées, on
     * n'est pas en combat »). La fenêtre vit sur `etat_personnage_quete.
     * capacites_combat` (une colonne, jamais le cache) et se réarme au MÊME
     * instant et par le MÊME prédicat que la récupération des Styles
     * Élémentaires — `MoteurSorts::monstreEnVue()`, dans
     * `MoteurSorts::rythmerBuffsDeVue()`. N'écris jamais un second « un
     * monstre me voit ».
     * Lecteur : `Partie\Equipement::relanceCruelle()`, consulté par
     * `Partie\ResolveurTour::frapper()`.
     */
    public const RELANCE_DE_ATTAQUE_RATE = 'relance_de_attaque_rate';

    /**
     * Allégée (200 or, armure) : « Annule le malus de déplacement de
     * l'armure lourde (récupère le 1d6, règle AP) » (reference/04_market.md).
     * Le NOM garde « malus » par continuité avec la carte de Forge, mais son
     * effet est désormais de récupérer le d6 (`DEPLACEMENT_SANS_D6`) plutôt
     * que d'annuler un chiffre — même carte, même geste : « récupère le
     * 1d6 ». Symétrique en LECTURE de `DEPLACEMENT_SANS_D6` : une pièce qui
     * porte les deux sur le MÊME exemplaire voit son propre dé compter à
     * nouveau — jamais une pièce forgée qui rendrait le dé d'une AUTRE armure.
     * Lecteur : `Partie\Equipement::deDeplacementAnnule()`, le même point de
     * passage que lit déjà `MenuMoteur::deplacementDuTour()` ET
     * `ResolveurTour::resoudreDeplacement()`.
     */
    public const ANNULE_MALUS_DEPLACEMENT = 'annule_malus_deplacement';

    /**
     * Gardée (250 or, armure/bouclier) : « Ignore le premier état subi d'un
     * combat (étourdi / apeuré) » (reference/04_market.md). La liste des
     * états couverts est PORTÉE PAR LA DONNÉE (`['Étourdi', 'Apeuré']`), pas
     * câblée dans le moteur : celui-ci ne fait que confronter le nom de la
     * condition qu'on s'apprête à poser à ce que CETTE pièce déclare. Même
     * cadence et même réarmement que {@see self::RELANCE_DE_ATTAQUE_RATE}
     * (`capacites_combat`, `MoteurSorts::rythmerBuffsDeVue()`).
     * Lecteur : `Partie\Equipement::ignorerPremierEtatDuCombat()`, consulté
     * là où une condition de contrôle du MJ est POSÉE sur un héros
     * (`Partie\MoteurDread::sortDreadControle()`, juste avant
     * `poserConditionHeros()`).
     */
    public const IGNORE_PREMIER_ETAT_DU_COMBAT = 'ignore_premier_etat_du_combat';

    // -------------------------------------------------------------- CHARGES

    /**
     * Nombre d'utilisations INITIAL de l'objet — « There are only 4 arrows with
     * this bow. It becomes useless afterwards » (Arc elfique de Vindication).
     *
     * Le restant vit sur l'exemplaire (`inventaire.charges`), pas sur le
     * catalogue : deux héros portent le même arc avec des flèches différentes.
     * À zéro l'objet devient INERTE — il reste au sac, son effet ne s'applique
     * plus. Rien n'est détruit : un objet qui disparaîtrait seul du sac serait
     * une surprise, pas une règle.
     * Lecteur : `Partie\MoteurCharges`.
     */
    public const CHARGES = 'charges';

    /**
     * Chaque flèche inflige N points de Body, SANS jet d'attaque ni défense, sauf
     * si la cible obtient un **bouclier noir** sur un unique dé de combat.
     *
     * ⚠ ARBITRAGE DE RENÉ (2026-09-16), qui remplace la carte : « Inflige
     * automatiquement 3 de dommages par flèche sauf si un bouclier noir est tiré
     * sur un dé. 4 flèches, après l'arc est détruit. Elfe seulement. » La carte
     * *Elven Bow of Vindication* disait « instantly kills any one monster » —
     * une mort instantanée qui effaçait un boss comme un gobelin. La clé
     * `tue_sauf_bouclier_noir` a disparu avec elle.
     *
     * S'accompagne TOUJOURS de `charges` : quatre flèches, puis l'arc se brise
     * (`MoteurCharges::consommer()`).
     * Lecteur : `ResolveurTour::flecheDeVindication()`.
     */
    public const DEGATS_SAUF_BOUCLIER_NOIR = 'degats_sauf_bouclier_noir';

    /**
     * Annule intégralement les dégâts d'une NATURE donnée (`App\Engine\TypeDegat`)
     * — « prevents the wearer from being affected by the next two Fire or Chaos
     * Fire spells they encounter. The ring turns to ash after protecting the
     * wearer from the second spell » (Anneau de Feu).
     *
     * Immunité, pas réduction : la carte dit « not affected », pas « moins ».
     * ⚠ Chargée par défaut (`CHARGES` à côté), mais pas TOUJOURS : l'Anneau de
     * Chaleur (Ring of Warmth) ne porte aucune charge sur sa carte — l'absence
     * de `charges` fait de son immunité une protection PERMANENTE tant que la
     * pièce est portée, le comportement par défaut de tout objet sans compteur
     * (`MoteurCharges` : « objet SANS `effet.charges` est illimité »), pas une
     * exception à inventer pour lui.
     * Lecteur : `MoteurSorts::absorbeDegat()`, consulté par les trois chemins
     * qui blessent un héros — un sort de héros en tir ami, un sort de Dread, et
     * les dégâts de TERRAIN typés (`ResolveurTour::saignerParTerrain()` /
     * `saignerSurRiviere()`, Chambre forte de glace et Rivière gelée).
     *
     * ⚠ `froid` (2026-11-12) couvre Morsure de Froid (Chill, Dread) et les deux terrains de glace — la Morsure du Froid du
     * héros (2026-11-13) n'en est une source qu'en frappant des MONSTRES, que rien ici ne protège — et RIEN d'autre : la Tempête
     * de Glace n'en porte plus, parce que le Brassard de Glace la nomme à part (`REDUIT_DEGATS_DE_SORT`, réduction de 1, pas
     * une immunité) et que l'Anneau de Chaleur ne la nomme pas du tout. Mind Freeze n'a aucune nature : `IMMUNITE_SORTS_NOMMES`.
     *
     * ⚠ Depuis *Potion of Fire Resistance* (Wizards of Morcar, 2026-10-06),
     * cette même clé se porte aussi sur un BUFF de potion plutôt qu'un objet
     * ÉQUIPÉ — « completely unaffected by the next magical fire attack, spell
     * or trap ». `absorbeDegat()` consulte désormais les DEUX : l'équipement
     * à charges d'abord, puis les buffs actifs (`MoteurSorts::buffsSorts()`,
     * détachés au premier coup absorbé — une potion n'a pas de compteur de
     * charges à décrémenter, elle est déjà bue).
     */
    public const IMMUNITE_DEGAT = 'immunite_degat';

    /**
     * Annule les effets du PROCHAIN sort à DÉGÂTS lancé sur le buveur, quelle
     * que soit sa nature — « ignore the effects of the next damaging spell
     * cast on them » (*Potion of Magic Resistance*, Wizards of Morcar, doc 18).
     *
     * ⚠ PAS une réutilisation d'`IMMUNITE_DEGAT` : celle-ci exige une NATURE de
     * dégât précise (`type_degat`) pour s'opposer, et plusieurs sorts de Dread
     * à dégâts fixes (*Death Bolt*) n'en portent aucune — cette potion-ci
     * bloque le sort quel qu'il soit, une seule fois.
     * Lecteur : `MoteurSorts::annuleProchainSortDegats()`, consulté par
     * `MoteurDread::sortDreadDegats()` AVANT le producteur — portée aux seuls
     * dégâts de BODY lancés par un sort de Dread (le seul point sourcé par la
     * carte) ; les dégâts de MIND (`infligerMindAHeros()`) restent hors
     * périmètre, nommé plutôt qu'oublié.
     */
    public const ANNULE_PROCHAIN_SORT_DEGATS = 'annule_prochain_sort_degats';

    /**
     * Absorbe des dégâts de MIND un point à la fois, sur un COMPTEUR de
     * charges qui décroît d'UNE unité par point encaissé (pas par instance de
     * sort, contrairement à `IMMUNITE_DEGAT`) — « Orbe Céleste / Sky Orb :
     * absorbe 4 points de dégâts de Mind, un jeton à la fois, puis se brise »
     * (Mage of the Mirror, `config/cartes.php`). Toujours accompagnée de
     * `CHARGES` : sans compteur, l'absorption serait illimitée, ce que
     * « puis se brise » exclut.
     *
     * ⚠ PAS une réutilisation d'`IMMUNITE_DEGAT` : celle-là bloque une NATURE de
     * dégât en entier, celle-ci grignote un MONTANT quel que soit le sort qui le
     * cause — *Gel de l'Esprit* (Mind Freeze) n'a d'ailleurs aucun `type_degat`,
     * la carte ne dit jamais « feu » ni « froid ».
     * Lecteur : `MoteurSorts::absorbePartielDegatMind()`, consulté par
     * `MoteurDread::sortDreadMind()` avant `MoteurDegats::infligerMindAHeros()`.
     */
    public const ABSORBE_DEGATS_MIND = 'absorbe_degats_mind';

    /**
     * IMMUNITÉ À DES SORTS DE DREAD NOMMÉS — `['Gel de l\'Esprit']` : le porteur n'est JAMAIS la cible de ces sorts, et
     * le moteur ne le choisit donc pas pour victime. La pièce déclare les NOMS ; le moteur ne connaît pas « Mind Freeze ».
     *
     * « This powerful item grants its wearer immunity to Mind Freeze and Chill spells » (Brassard de Glace, Frozen Horror
     * p. 35). Chill, lui, est déjà couvert par `IMMUNITE_DEGAT: froid` (sa nature est `froid`) : cette clé-ci ne sert qu'à
     * Mind Freeze, qui n'a AUCUNE nature de dégât — `IMMUNITE_DEGAT` ne pouvait pas l'atteindre.
     *
     * Immunité TOTALE sur les sorts listés, sans charge : une cible qui ne peut pas être choisie n'a rien à subir.
     * Lecteur : `Partie\Equipement::immuniseSortNomme()`, consulté par `MoteurDread::cibleMindFreeze()` — le SEUL choix de
     * cible de Gel de l'Esprit, lu aussi par `sortUtilisable()` : un boss qui ne voit que des porteurs ne le lance pas.
     * (2026-11-12.)
     */
    public const IMMUNITE_SORTS_NOMMES = 'immunite_sorts_nommes';

    /**
     * RÉDUCTION DES COUPS D'UN SORT DE DREAD NOMMÉ — `{sort: 'Tempête de Glace', points: 1}` : chaque coup de ce sort reçu
     * par le porteur fait N points de moins, plancher zéro.
     *
     * ⚠ PAS une immunité : « It also reduces the damage from an Ice Storm spell by 1 point for the armband wearer only »
     * (Brassard de Glace). Une immunité à la nature `froid` l'annulerait entière — c'est pourquoi la Tempête de Glace n'a
     * plus de `type_degat` (`SortDreadSeeder`, 2026-11-12).
     *
     * Lecteur : `Partie\Equipement::reductionDegatsDeSort()`, consulté par `MoteurDegats::infligerAHeros()` — le point de
     * passage unique des dégâts de héros — pour un coup de sort NOMMÉ : `SOURCE_SORT_DREAD` (Dread) ou `SOURCE_TIR_AMI` (le
     * même sort lancé par un héros, parchemin de Tempête de Glace, 2026-11-13). Publié par `dernierModificateurs()`
     * (`sur: degats`), donc dans `sort_dread.resultats[].modificateurs` ou `resultats[].modificateurs` : un effet automatique
     * qui ne se dit pas est injouable. (2026-11-12.)
     */
    public const REDUIT_DEGATS_DE_SORT = 'reduit_degats_de_sort';

    // ------------------------------------------------------- ÉCONOMIE DE SORTS

    /**
     * Rend des sorts épuisés au porteur. **`true` = tous** — « restores all
     * spells that Hero possessed at the beginning of the quest » (Parchemin de
     * Sorts) ; un **entier = ce nombre-là**, ce qu'exigent deux cartes
     * officielles : Potion de magie (« recover up to 3 spells you have cast
     * during this quest ») et Potion de rappel (un seul, Elfe).
     *
     * ⚠ La clé n'a pas changé de nom en changeant de type : `! empty()` reste
     * vrai dans les trois cas, donc aucun appelant existant ne bouge.
     *
     * À distinguer du nœud *Concentration*, qui en récupère un en sacrifiant le
     * tour. Lecteurs : `MoteurPotions` (consommable), `Partie\Equipement::equiper()`
     * (pièce à charge, dépensée en l'enfilant).
     */
    public const RESTAURE_SORTS = 'restaure_sorts';

    /**
     * Un SECOND sort dans le même tour — « This magical wand allows the Elf or
     * Wizard to cast two separate and different spells on his turn instead of
     * one single spell » (Baguette de Rappel, texte retenu par René le
     * 2026-11-05). « Different » est la règle commune de
     * `MoteurSorts::lanceCeTour()`.
     *
     * Exactement le pouvoir du nœud *Réserve arcanique*, mais accordé par un
     * OBJET : les deux passent par `etat.bonus_sort_utilise`, donc ils ne se
     * cumulent pas (un magicien équipé n'obtient pas trois sorts).
     * Lecteurs : `MenuMoteur`, `ResolveurTour`.
     */
    public const SECOND_SORT_PAR_TOUR = 'second_sort_par_tour';

    /**
     * Le sort DÉCLARÉ au premier tour se lance deux fois dans la quête (Anneau de
     * Sort, carte © 2024 : « At the beginning of each quest, you must declare
     * which spell is stored in the ring »).
     *
     * ⚠ Jusqu'au 2026-11-05, écart assumé : l'anneau gardait le premier sort
     * lancé. René le retire : fenêtre IMPOSÉE au premier tour du porteur.
     * Lecteur : `App\Partie\MoteurAnneauDeSort` (déclaration, garde, fermeture).
     */
    public const SORT_NON_EPUISE = 'sort_non_epuise';

    // --------------------------------------------------------------- JAUGES

    /**
     * Points de Body MAXIMUM en plus tant que la pièce est portée — « adds 2
     * Body points and 1 Mind point to the Barbarian's totals » (Amulette du
     * Nord et ses trois sœurs de classe).
     *
     * Les gagner DONNE les points ; les perdre écrête la valeur courante.
     * Lecteur : `Partie\Equipement::appliquerEcartJauges()`.
     */
    public const BONUS_PV_BODY_MAX = 'bonus_pv_body_max';

    /** Idem pour le Mind (Talisman du Savoir : +2). */
    public const BONUS_PV_MIND_MAX = 'bonus_pv_mind_max';

    // ------------------------------------------------------- OUTIL ET MATÉRIEL

    /**
     * Permet de désamorcer un piège — « you must possess a tool kit (or be the
     * dwarf) » (LR p. 19). Lecteur : `Partie\MoteurPieges`.
     */
    public const PERMET_DESAMORCAGE = 'permet_desamorcage';

    /**
     * DÉTRUIT UN GLYPHE — *Glyph Key Scroll* (livret de quêtes de First Light, p. 6) : « Use this scroll at any time to
     * destroy a discovered magical glyph, no action required. This scroll has no effect on magical glyphs disturbed by
     * looting. After you use this scroll, it disappears. » Objet d'une quête construite (mode classique, lot K6).
     * Lecteur : `Classique\Glyphes`, par `Equipement::parcheminDeGlyphe()`.
     */
    public const DETRUIT_GLYPHE = 'detruit_glyphe';

    /**
     * Tue d'office les créatures dont le `monstres.nom_base` est listé — Eau
     * bénite : « It kills any undead creature (skeleton, zombie, or mummy) »
     * (carte © 2021, doc 16 §2.1bis).
     *
     * ⚠ La liste vit ICI, sur l'objet, et **aucun tag « mort-vivant » n'est
     * inventé** sur `monstres` : c'est déjà ainsi que la Lame des Esprits
     * (`des_attaque_contre`) et le Fléau des Orques (`attaque_double_contre`)
     * nomment leurs cibles. Le test porte sur `nom_base`, JAMAIS sur le nom
     * habillé par l'IA — sinon l'eau bénite cesserait de reconnaître un
     * squelette à la première quête narrée.
     *
     * Lecteur : `ResolveurTour::resoudreUsageObjet()`.
     */
    public const TUE_CREATURES = 'tue_creatures';

    /**
     * Pose une tuile de chausse-trappes sur la case traversée — « If a creature
     * moves onto a caltrops tile, they roll one combat die. If it lands on a
     * white shield, they may continue their movement » (carte © 2023).
     *
     * Vit dans la couche `cartes.grille['chausse_trappes']`, au même niveau que
     * `leviers` / `pieges` / `mobilier`, mais posée AU RUNTIME.
     * Lecteurs : `ResolveurTour::resoudreUsageObjet()` (pose) et
     * `ResolveurTour::tronquerSurChausseTrappes()` (effet, héros ET monstres).
     */
    public const POSE_CHAUSSE_TRAPPES = 'pose_chausse_trappes';

    /**
     * Enfume un monstre adjacent — « all heroes move unseen through the
     * monster's space » jusqu'à son prochain tour (carte © 2023).
     *
     * Pose la condition monstre `enfume` (`instances_monstres.habillage`), lue
     * par `FabriqueGrille::pour()` : le monstre sort de `$occupees`, donc il ne
     * bloque plus NI le mouvement NI la ligne de vue — les deux tombent
     * ensemble parce que c'est la seule boucle d'occupation du moteur.
     */
    public const ENFUME_MONSTRE_ADJACENT = 'enfume_monstre_adjacent';

    /**
     * Le porteur est « toujours considéré armé de » l'arme nommée —
     * Bandoulière : « you are always considered to be armed with a dagger »
     * (carte © 2022, Rogue uniquement).
     *
     * ⚠ Il ne gagne AUCUN dé : il gagne les règles qui exigent cette arme
     * (l'Ambidextrie du Rogue, la fermeture des techniques mains nues). Aucune
     * arme virtuelle n'est injectée dans `Equipement::armesEnMain()`, dont les
     * entrées sont de vraies lignes d'inventaire qu'on supprime et qu'on
     * équipe. Lecteur : `Equipement::compteCommeArme()`.
     */
    public const COMPTE_COMME_ARME = 'compte_comme_arme';

    /**
     * Cette arme EST une arme de base nommée — *Fléau des Orques* est une épée
     * courte, *Lame Fantôme* une dague (confirmations officielles d'Avalon
     * Hill rapportées par la compilation d'errata Ye Olde Inn), *Serre du
     * Corbeau* aussi (sa carte : « when using THIS DAGGER »). Errata 2021 B2,
     * 2026-10-01.
     *
     * Ce que ça change : les règles qui NOMMENT une arme la reconnaissent sous
     * son nom d'artefact — l'Ambidextrie du Rogue (« with a shortsword or
     * dagger ») et la liste blanche du Moine (« dagger, crossbow, handaxe,
     * shortsword, staff »). Aucun dé, aucune autre règle : le nom de catalogue
     * reste celui de l'artefact.
     *
     * ⚠ Ce n'est PAS `COMPTE_COMME_ARME` : la Bandoulière compte depuis le SAC
     * (« always considered to be armed »), une arme `est_une` ne compte que
     * pour ELLE-MÊME, là où une règle examine l'arme en main.
     * Lecteur : `Equipement::estArmeDeType()`.
     */
    public const EST_UNE = 'est_une';

    // ----------------------------------------------------------- CONSOMMABLES

    /** Soin d'un montant FIXE de PV Body (potion de marché). `MoteurPotions`. */
    public const SOIN_PV_BODY = 'soin_pv_body';

    /**
     * Soin TIRÉ AU DÉ : `soin_pv_body_de: 6` = 1d6 (Fiole de soin du deck de
     * fouille). ⚠ Mécanique **de nous** : toutes les potions officielles
     * soignent un montant annoncé. `MoteurPotions`.
     */
    /**
     * TIRAGE AU DÉ DE COMBAT (Spirit Queen's Torment, quête 4, G0053 p. 13 : « If a hero drinks one, they roll 1 combat die.
     * A different effect takes place for each roll result. On a white shield: they roll 1 red die and restore that many Body
     * Points. On a skull: they immediately take on the effects of a Potion of Battle. On a black shield: they lose 1 Body
     * Point. ») — la potion de fortune. Valeur : une table `face → effet`, où `potion: 'Nom'` désigne l'effet d'une AUTRE
     * potion du catalogue (lu, jamais recopié). Lu UNE fois, en tête de `MoteurPotions::boire()`, qui résout la face et
     * continue avec l'effet tiré.
     */
    public const TIRAGE_DE_COMBAT = 'tirage_de_combat';

    /**
     * PERTE DE BODY à qui boit (Spirit Queen's Torment, potion de fortune, « on a black shield: they lose 1 Body Point »).
     * Valeur : le nombre de PV de Body perdus. Lu par `MoteurPotions::boire()`, qui passe par `MoteurDegats::infligerAHeros()`.
     */
    public const PERTE_PV_BODY = 'perte_pv_body';

    /**
     * Sous-clé d'une face de `TIRAGE_DE_COMBAT` : « immediately take on the effects of a Potion of Battle » (G0053 p. 13).
     * Valeur : le NOM d'une autre potion du catalogue, dont l'effet est lu (jamais recopié). Lue par `MoteurPotions::tirerFortune()`.
     */
    public const TIRAGE_POTION = 'potion';

    public const SOIN_PV_BODY_DE = 'soin_pv_body_de';

    /** Soin d'un montant fixe de PV Mind. `MoteurPotions`. */
    public const SOIN_PV_MIND = 'soin_pv_mind';

    /** Bonus TEMPORAIRE de dés d'attaque — s'accompagne toujours d'une `duree`. */
    public const BONUS_DES_ATTAQUE = 'bonus_des_attaque';

    /**
     * Bonus TEMPORAIRE de dés au prochain JET DE BODY (René, 2026-11-06 : « une potion de force devrait aussi donner un
     * bonus de 2 dés au test de force »). La Potion de force le porte À CÔTÉ de `bonus_des_attaque`, et ses dés vont au
     * PREMIER des deux (« une seule gorgée, un seul bonus ») : l'attaque dépense le buff entier (`duree`), un jet de Body
     * aussi (`MoteurSorts::consommerBonusJetBody()`). Lecteur : `MoteurSorts::bonusJetBody()`, via le point de passage de
     * tous les jets de Body d'un héros, `ResolveurTour::jetDeBody()`.
     */
    public const BONUS_DES_BODY = 'bonus_des_body';

    /**
     * Bonus TEMPORAIRE de dés de défense — s'accompagne toujours d'une `duree`.
     * Lu sur les potions, les buffs de sort et les améliorations de Forge : jamais
     * sur une PIÈCE, qui se lit par `des_defense` (`LUES_SUR_UNE_PIECE`).
     */
    public const BONUS_DES_DEFENSE = 'bonus_des_defense';

    /**
     * Une **seconde attaque** ce tour (Potion d'héroïsme), et non des dés en
     * plus : chez nous l'attaque vient de l'arme, un bonus de dés n'aurait pas
     * rendu la carte. `MoteurPotions`, `etat.attaque_supplementaire`.
     */
    public const ATTAQUE_SUPPLEMENTAIRE = 'attaque_supplementaire';

    /** Nom de la condition posée par le consommable. `MoteurSorts::appliquerBuffPotion()`. */
    public const CONDITION_APPLIQUEE = 'condition_appliquee';

    /** Nom de la condition retirée (Antidote). `MoteurPotions`. */
    public const RETIRE_CONDITION = 'retire_condition';

    /**
     * Une RELANCE des dés d'attaque ratés — Potion de bataille : « It allows
     * you 1 reroll of your Attack dice » (carte © 2021).
     *
     * Le calcul existait déjà pour le nœud *Coup puissant*
     * (`Engine\Combat::relancerRatees()`, qui garde les réussites) ; la potion
     * ne fait qu'ouvrir un second déclencheur.
     * Lecteur : `ResolveurTour::frapper()`.
     */
    public const RELANCE_DES_ATTAQUE = 'relance_des_attaque';

    /**
     * Multiplie les dégâts d'UNE attaque — Potion de force glaciale : « their
     * next attack causes twice as many Body Points of damage as are rolled »
     * (carte © 2022, Barbare seul).
     *
     * ⚠ Passe par `ResultatAttaque::avecDegatsMultiplies()` et jamais par une
     * multiplication à la main : `frapper()` relit `pvBodyApres` cinq fois
     * (écriture, mort de la cible, regain de sort, bark, payload), et deux
     * vérités s'y contrediraient. Lecteur : `MoteurSorts::multiplicateurDegats()`.
     */
    public const MULTIPLICATEUR_DEGATS = 'multiplicateur_degats';

    /**
     * Cases de déplacement EN PLUS pour ce tour — Potion de dextérité : « adds
     * 5 movement squares to your next dice roll » (carte © 2021).
     *
     * ⚠ Homonyme d'une mécanique de COMPÉTENCE (`competences.effet.mecanique =
     * bonus_deplacement`, nœuds *Pas léger* / *Charge*), qui vit dans une autre
     * table et modifie `personnages.deplacement_base` en permanence. Ici c'est
     * un buff temporaire. Lecteur : `ResolveurTour::pointsDeplacement()`, et
     * son miroir obligatoire dans `MenuMoteur` — sans quoi le menu annonce une
     * portée que le résolveur refuse.
     */
    public const BONUS_DEPLACEMENT = 'bonus_deplacement';

    /**
     * Le franchissement de fosse réussit d'office — l'autre moitié de la Potion
     * de dextérité : « or guarantees one successful pit jump ».
     *
     * Le jet a QUAND MÊME lieu et le joueur voit ce que la potion lui a
     * épargné, exactement comme le *Dragon bondissant* du Moine
     * (`ResultatJet::force()`). Lecteur : `ResolveurTour::resoudreFranchissement()`.
     */
    public const SAUT_FOSSE_AUTOMATIQUE = 'saut_fosse_automatique';

    /**
     * Multiplie les dés de déplacement — Potion de vitesse : « roll twice as
     * many dice as usual the next time you move » (carte © 2021).
     *
     * Aucun lecteur neuf : `MoteurSorts::multiplicateurDeplacement()` existe
     * pour Vent Véloce et lit déjà les buffs de source `potion:` autant que
     * `sort:`.
     */
    public const DEPLACEMENT_MULTIPLIE = 'deplacement_multiplie';

    /**
     * Révèle pièges ET portes secrètes en ligne de vue — Potion de vision :
     * « enables an Elf to see all secret doors and regular traps […] within
     * their line of sight » (carte © 2023, Elfe seul).
     *
     * S'arrête au premier sang (`duree: premier_degat_subi`, déjà câblée par
     * `Personnage::booted()`). Lecteurs : `MoteurPieges::revelerEnVue()` et
     * `MoteurPortes::revelerSecretesEnVue()`.
     */
    public const REVELE_PIEGES_ET_PORTES_EN_VUE = 'revele_pieges_et_portes_en_vue';

    /**
     * Ramène Body ET Mind au niveau du DÉBUT DE LA QUÊTE — Potion de
     * restauration supérieure (carte © 2023).
     *
     * Chez nous c'est littéralement « au maximum » : `DemarreurQuete` remet les
     * deux jauges à leur plafond à chaque quête, donc rien n'a besoin de
     * mémoriser un état de départ. `MoteurPotions`.
     */
    public const RESTAURE_JAUGES_DEPART = 'restaure_jauges_depart';

    /**
     * Transforme une pièce d'équipement du buveur en or — « discard one piece
     * of equipment to gain 100 gold coins » (*Potion of Alchemy*, carte de
     * trésor, Wizards of Morcar, doc 18). La VALEUR est le montant d'or rendu.
     *
     * ⚠ Choix de la pièce défaussée NON exposé au joueur (pas de paramètre
     * d'API) : `MoteurPotions::boire()` prend la première arme/armure/outil/
     * parchemin de l'inventaire du buveur — rien à défausser → la potion ne
     * fait rien, annoncé comme tel plutôt que silencieux.
     * Lecteur : `MoteurPotions::boire()`.
     */
    public const TRANSMUTE_EQUIPEMENT_EN_OR = 'transmute_equipement_en_or';

    /**
     * Remise sur le recrutement mercenaire — « Drink this potion between
     * quests when you want to hire Mercenaries. You may hire up to three
     * Mercenaries for 25 gold coins each less than normal » (*Potion of Charm*,
     * carte de trésor, Wizards of Morcar, doc 18, relue à l'image 2026-10-08).
     * La VALEUR est la remise par recrutement, en pièces d'or.
     *
     * ⚠ ÉTAT DURABLE, jamais une remise tant qu'on possède la potion (la
     * première version, fausse, la lisait sur l'inventaire). `MoteurPotions::
     * boire()` la transforme en `personnages.rabais_recrutement_po` ET ajoute
     * `RECRUTEMENTS_A_RABAIS` à `personnages.recrutements_a_rabais` ; c'est
     * `MercenaireController::recruter()` qui en consomme UN par recrutement.
     * Lecteurs : `MoteurPotions::boire()` (écriture) et
     * `MercenaireController::recruter()` (consommation).
     */
    public const RABAIS_RECRUTEMENT_MERCENAIRE = 'rabais_recrutement_mercenaire';

    /**
     * Nombre de recrutements à rabais accordés par la potion — « up to three »
     * (*Potion of Charm*). Lu par `MoteurPotions::boire()`, seul.
     */
    public const RECRUTEMENTS_A_RABAIS = 'recrutements_a_rabais';

    /**
     * Les clés qui ne se boivent QU'AU HUB, entre deux quêtes (hors de toute
     * quête) : une potion qui en porte une n'est jamais offerte dans le menu
     * de quête (`MenuMoteur`), refusée par le résolveur (`MoteurPotions::
     * boire()`) — et acceptée par `POST /groupes/{id}/potions/boire-au-hub`.
     * Une seule clé aujourd'hui : la Potion of Charm.
     */
    public const CLES_AU_HUB = [self::RABAIS_RECRUTEMENT_MERCENAIRE];

    /** Cette fiche d'effet porte-t-elle une clé qui ne se boit qu'au hub ? */
    public static function estAuHub(array $effet): bool
    {
        return array_intersect(self::CLES_AU_HUB, array_keys($effet)) !== [];
    }

    /**
     * Une seule potion de ce type par tour — Potion de dextérité : « If you
     * purchase more than one of these potions, you may use only one potion per
     * turn » (carte © 2021).
     *
     * ⚠ La garde ne porte QUE sur les potions marquées : c'est ce que dit la
     * carte, et brider les quatorze autres inventerait une règle. Compteur
     * réutilisé : `etat_personnage_quete.capacites_tour`. `MoteurPotions`.
     */
    public const UNE_PAR_TOUR = 'une_par_tour';

    /**
     * Quand le buff s'arrête — vocabulaire `DureeEffet`, PAS libre.
     * Un objet qui pose un bonus sans `duree` ne s'arrête jamais : c'est
     * exactement le bug qui a rendu la Potion de défense permanente.
     */
    public const DUREE = 'duree';

    // ------------------------------------------------- ARTEFACTS ACTIVABLES
    //
    // Trois cartes officielles (doc 16 §9.2) réunissent sur un OBJET ce qui
    // existait déjà sur des SORTS. Aucune mécanique neuve : ces mots-clés
    // n'ouvrent que le chemin — la liste « Utiliser un objet », le ciblage, et
    // la résolution qui délègue aux lecteurs de sorts.

    /** L'objet entre dans la liste « Utiliser un objet » sans être un consommable. */
    public const ACTIVABLE = 'activable';

    /**
     * Qui l'objet vise : `soi` · `heros` · `heros_adjacent` · `monstre`
     * (vocabulaire de MotsClesSort). `heros_adjacent` (2026-09-11) : le
     * porteur ou un voisin orthogonal, pour les potions — la restriction de
     * classe d'un objet porté suit alors le DESTINATAIRE, jamais le porteur.
     */
    public const CIBLE = 'cible';

    /** Créneau dépensé par l'usage : `action` ou `gratuit`. */
    public const COUT = 'cout';

    /** Le porteur traverse la ROCHE (Cape des Ombres) — lecteur MoteurSorts::traverseRoche(). */
    public const FRANCHIT_MUR = 'franchit_mur';

    /** Le porteur traverse les FIGURES (Poudre, Cape) — MoteurSorts::franchitFigures(). */
    public const FRANCHIT_FIGURES = 'franchit_figures';

    /** La cible saute son prochain tour (Sceptre de Télékinésie). */
    public const SAUTE_TOUR = 'saute_tour';

    /**
     * Comment la cible résiste à son `saute_tour` — `rupture_6_par_mind` : un jet
     * de rupture, un 6 libère (`MoteurSorts::tenterRupture()`). Lue par
     * `ResolveurTour::resoudreArtefactActivable()` : SANS clé, pas de jet. La
     * valeur était ignorée jusqu'au 2026-10-09 (règle câblée en dur, clé
     * décorative sur le Sceptre) ; elle décide désormais.
     */
    public const RESISTANCE = 'resistance';

    /** Dés de défense retirés à la cible (Lame Fantôme) — ResolveurTour::frapper(). */
    public const IGNORE_DEFENSE_MONSTRE = 'ignore_defense_monstre';

    /** Remet debout un héros tombé (Élixir de Vie) — resoudreArtefactActivable(). */
    public const RELEVE = 'releve';

    /**
     * CADENCE d'usage : `une_fois_par_quete`, `une_fois_par_tour`, ou — depuis
     * la Forge du Nain, 2026-09-19 — `une_fois_par_combat`.
     *
     * ⚠ À ne pas confondre avec {@see self::CHARGES}, et la confusion a coûté
     * six artefacts (2026-09-03). Une charge est un TOTAL qui ne se réarme
     * jamais — « there are only 4 arrows with this bow » ; une fréquence est une
     * cadence qui repart à chaque quête — « once per quest ». Dire la seconde
     * avec la première donnait « une fois par CAMPAGNE ».
     *
     * Deux chemins de lecture COEXISTENT, selon d'où vient l'objet : un objet
     * du catalogue (`objets.effet.frequence`, l'immense majorité — potions et
     * artefacts activables) passe par `MoteurCharges::fenetreOuverte()` /
     * `consommerUsage()`, qui range la fenêtre dans le compteur des
     * compétences (`etat_personnage_quete.capacites_utilisees` ou
     * `capacites_tour`, selon la valeur). Une amélioration de FORGE
     * (`inventaire.ameliorations[0].effet.frequence`, aujourd'hui la seule
     * porteuse de `une_fois_par_combat`) n'y passe PAS — `MoteurCharges` ne
     * connaît que `objets.effet` — et se lit à la place par
     * `Partie\Equipement::relanceCruelle()` /
     * `Partie\Equipement::ignorerPremierEtatDuCombat()`, sur la colonne
     * `etat_personnage_quete.capacites_combat`. Elle naît vide avec la quête
     * et voyage déjà dans le snapshot.
     */
    public const FREQUENCE = 'frequence';

    /**
     * Rend tout ce qu'une SOURCE de dégâts a coûté au porteur pendant la quête,
     * au lieu d'un montant forfaitaire.
     *
     * ⚠ Écrit pour la *Plume anti-poison* — « restores ANY of the owner's Body
     * Points lost by poisoning » — que nous rendions par un forfait de 2 PV,
     * faute de savoir combien le poison avait pris. `MoteurDegats` mémorise
     * désormais le cumul par source sur l'état de quête.
     *
     * Lecteur : `MoteurPotions::soignerParSource()`.
     */
    public const SOIN_SOURCE = 'soin_source';

    /**
     * Dés ajoutés au jet de RÉSISTANCE MENTALE contre un sort de Dread
     * (*Écailles d'Elethorn*). Lecteur : `MoteurSorts::desResistanceMentale()`,
     * point de passage unique du jet de résistance et du contresort.
     */
    public const BONUS_DES_RESISTANCE_MENTALE = 'bonus_des_resistance_mentale';

    /**
     * L'objet propose la RÉACTION de plancher de PV (*Cendres du Phénix*) :
     * « when a hero is reduced to 0 Body Points, instead reduce them to 1 ».
     *
     * ⚠ La mécanique existait comme réaction de TALENT (le Chevalier) ; la
     * réaction n'interrogeait que des nœuds d'arbre, jamais le sac. Lecteur :
     * `MoteurReactions::artefactPlancherPv()`.
     */
    public const PLANCHER_PV = 'plancher_pv';

    // -------------------------------------------------------------- PARCHEMIN

    /** Sort lancé par le parchemin — autorité. `ResolveurTour::resoudreParchemin()`. */
    public const SORT_ID = 'sort_id';

    /** Confort d'affichage : le nom du sort, qui double celui de la pièce. */
    public const SORT_NOM = 'sort_nom';

    /** Copie d'affichage de `sorts.difficulte_parchemin`, qui reste l'autorité. */
    public const DIFFICULTE_NON_LANCEUR = 'difficulte_non_lanceur';

    /**
     * Relance conditionnée à la FACE obtenue — *Serre du Corbeau* : « When using
     * this dagger, roll 2 Attack dice. On your turn, you may reroll any 1 Attack
     * die that lands on a black shield » (carte © 2023).
     *
     * ⚠ À ne pas confondre avec `relance_des_attaque`, qui relance des RATÉS
     * sans les regarder. Un bouclier noir est un raté parmi trois : servir la
     * Serre avec l'autre clé lui aurait donné trois fois sa portée.
     *
     * Forme : `'bouclier_noir'`, ou `['face' => 'bouclier_noir', 'nombre' => 1]`.
     * Lecteurs : `ResolveurTour::relanceParFace()` → `Engine\Combat::relancerFace()`.
     */
    public const RELANCE_DES_ATTAQUE_SUR_FACE = 'relance_des_attaque_sur_face';

    /**
     * Saut de piège au DÉ DE COMBAT — *Bottes de Lièvre* : « To jump over one
     * discovered trap per turn, roll anything but a black shield on 1 combat
     * die » (carte © 2022).
     *
     * Deux écarts avec notre franchissement ordinaire, et la clé porte les deux :
     * la cible passe de « une fosse » à TOUT piège découvert, et le jet cesse
     * d'être un JetCompetence de Body à difficulté. ⚠ L'élargissement ne vaut
     * que pour le PORTEUR — la règle des autres héros ne bouge pas.
     * Lecteurs : `MenuMoteur::objetsDeMateriel()` (l'offre) et
     * `ResolveurTour::resoudreFranchissement()` (la résolution).
     */
    public const SAUT_PIEGE_DE_COMBAT = 'saut_piege_de_combat';

    /**
     * Dés de déplacement EN PLUS — *Bottes elfiques* : « These boots grant the
     * Elf an extra red die for movement » (carte © 2023).
     *
     * ⚠ Un DÉ, pas des cases : `bonus_deplacement` (Potion de dextérité) ajoute
     * un nombre fixe, ici c'est le hasard qu'on élargit. Le plateau lance 2 dés
     * rouges et les bottes en donnent un troisième ; nous lançons socle + 1d6,
     * donc elles en donnent un DEUXIÈME.
     * Lecteur : `MenuMoteur::deplacementDuTour()` → `Engine\Deplacement::calculer()`.
     */
    public const DE_DEPLACEMENT_SUPPLEMENTAIRE = 'de_deplacement_supplementaire';

    /**
     * L'objet s'use quand tous les dés de déplacement tombent sur le MÊME
     * chiffre — *Bottes elfiques* : « The boots wear out if the Elf rolls
     * identical numbers on any 3 dice. »
     *
     * ⚠ Trois dés au plateau, DEUX chez nous (arbitrage de René, 2026-09-03) :
     * notre jet est socle + 1d6, les bottes le portent à 2d6, et exiger un
     * triple sur deux dés aurait rendu des bottes qui ne s'usent jamais. La
     * cadence d'usure change (1/6 au lieu de 1/36), la règle est la même :
     * elles meurent d'un jet trop régulier.
     * Lecteur : `MenuMoteur::deplacementDuTour()`.
     */
    public const USURE_SUR_DES_IDENTIQUES = 'usure_sur_des_identiques';

    /**
     * Ramène au point de départ de la quête tous les héros que le porteur VOIT
     * — *Anneau du Retour* : « this magical ring returns all heroes that the
     * ring wearer can see to the starting point of the quest » (carte © 2021).
     *
     * ⚠ Le porteur se voit lui-même (LR p. 8, la règle de ciblage des sorts),
     * il part donc avec les autres. Lecteur :
     * `ResolveurTour::resoudreArtefactActivable()`.
     */
    public const RAMENE_HEROS_AU_DEPART = 'ramene_heros_au_depart';

    /**
     * Le héros prend le contrôle de monstres d'une famille dans SA salle, pour
     * un tour — *Baguette d'Os* : « enables any hero to control all skeletons in
     * one room for one turn » (carte © 2023).
     *
     * Forme : `['nom_base' => 'Squelette']` — le nom de CATALOGUE, jamais celui
     * que l'IA a donné à la créature, sous peine que la baguette cesse de
     * reconnaître un squelette dès qu'une quête est narrée.
     * Lecteur : `ResolveurTour::resoudreArtefactActivable()`.
     */
    public const CONTROLE_MONSTRES = 'controle_monstres';

    /**
     * Force le monstre attaquant à relancer TOUTE sa volée — *Bouclier de
     * l'Aube* : « Once per quest, before any one hero's Defend dice are rolled,
     * you may use this shield's power to force the attacking monster to reroll
     * all Attack dice » (carte © 2023).
     *
     * ⚠ « any one hero » : le pouvoir protège N'IMPORTE QUEL héros, pas le seul
     * porteur — c'est une réaction offerte au voisin, comme la Parade au
     * bouclier. Lecteur : `MoteurReactions` (`ReactionEffet::RELANCE_ATTAQUE`).
     */
    public const RELANCE_ATTAQUE_MONSTRE = 'relance_attaque_monstre';

    /**
     * Renvoie au lanceur le sort d'un monstre — *Bâton Ancien* : « enables the
     * Elf to reflect any monster's spell back at the spellcaster. The
     * spellcaster and all other monsters in the same room suffer the full
     * effects of the spell, while the Elf and their companions are immune. »
     *
     * Lecteur : `MoteurReactions` (`ReactionEffet::REFLET_SORT`).
     */
    public const REFLET_SORT_DREAD = 'reflet_sort_dread';

    /**
     * *The Hearthkin Horn* (First Light, FL-Q p. 6) : « each hero places a
     * Hearthkin Skeleton on a square within their room or corridor ». Une
     * action, tous les héros debout de la quête à la fois, jamais une cible.
     *
     * ⚠ Les DEUX divergences notées ici jusqu'au 2026-10-04 sont CLOSES par
     * le chantier 3a (« un allié est TOUJOURS joué par son joueur ») et la
     * correction du même jour « les monstres attaquent les alliés » :
     *  - « plays right after the hero that placed it » — tenu : le Squelette
     *    joue désormais, comme tout allié, DANS le tour du héros qui le
     *    contrôle (`recruteur_personnage_id`, posé ici même par
     *    `ResolveurTour::resoudreCorHearthkin()`), via
     *    `OrdreDuTour::acteurActif()` / `MenuMoteur::genererMenuAllie()` —
     *    plus de phase alliée commune à part.
     *  - « defends on white shields » : tenu aussi — un monstre cible
     *    désormais la figure la plus proche, héros OU allié
     *    (`ResolveurTour::alliesCiblables()`), et se défend aux boucliers
     *    blancs comme un héros (`resoudreAttaqueMonstreSurAllie()`).
     * Lecteurs : `MenuMoteur::objetsDeMateriel()` (l'offre, gratuite en
     * créneau ACTION) et `ResolveurTour::resoudreCorHearthkin()` (la pose).
     * La pose passe par `AlliesInvoques::poser()` : le squelette est un allié
     * APPELÉ (`invoque_par_objet_id` = le cor), retiré en fin de quête comme le
     * Raptor, et jamais entretenu (2026-10-09 : il payait 10 po, faute de marqueur).
     */
    public const INVOQUE_SQUELETTES_HEARTHKIN = 'invoque_squelettes_hearthkin';

    // ------------------------------------------- JUNGLES OF DELTHRAK — LE BUTIN
    //
    // Les six artefacts du livret F9907 p. 50 et les quatre potions de
    // l'Alchimiste (p. 2) ne demandent que neuf mots-clés, tous lus ailleurs
    // que dans la donnée : les dés de défense, le Body maximum, le dé d'attaque
    // et le déplacement existaient déjà (`des_defense`, `bonus_pv_body_max`,
    // `des_attaque`, `portee`), et le terrain gênant a son point de passage
    // depuis le chantier carte (`ignore_terrain_entravant`, ci-dessous).

    /**
     * « You move unaffected through squares containing FURNITURE » (*Bracers of
     * the Wild*, p. 50) — « furniture » parmi d'autres choses dans la
     * *Spiderstep Elixir* (« revealed pit traps, hindering terrain, furniture,
     * and monsters »). Le meuble bloquant cesse de barrer le CHEMIN ; on le
     * traverse, on ne s'y arrête pas (aucune des deux cartes ne dit qu'on peut
     * finir son mouvement dessus).
     *
     * ⚠ Le MEUBLE seul : un mur de glace posé par un sort, un bloc de pierre
     * tombé d'un piège et un terrain bloquant ne sont pas du mobilier, et
     * restent des murs (`Grille::franchirMobilier()` ne lève que les cases que
     * `FabriqueGrille` a marquées comme mobilier).
     * Lecteur : `MoteurSorts::mobilierFranchi()` — porté OU bu (buff de potion),
     * relu par `DeplacementHeros::grille()` (le déplacement, l'aperçu et les
     * `destinations` publiées à la manette, la DÉCISION) et par `ResolveurTour`.
     */
    public const FRANCHIT_MOBILIER = 'franchit_mobilier';

    /**
     * Le héros ne paie pas le TERRAIN GÊNANT (sable, toile, jungle — 2 cases
     * par case, p. 4) : *Bracers of the Wild* et *Spiderstep Elixir*. Même clé
     * que le talent des Ronces complices (`MotsClesTalent`), même lecteur —
     * `MoteurSorts::terrainEntravantIgnore()` — : une seule question, trois
     * sources (talent, pièce portée, buff de potion).
     */
    public const IGNORE_TERRAIN_ENTRAVANT = 'ignore_terrain_entravant';

    /**
     * Les FOSSES DÉJÀ RÉVÉLÉES ne font pas tomber — *Spiderstep Elixir* : « move
     * unaffected through squares containing REVEALED pit traps ». Une fosse
     * cachée, elle, surprend toujours : la carte ne parle que des fosses que
     * l'on voit (états `detecte` et `fosse_ouverte`). Même sortie que la Forme
     * démoniaque (`piege_ignore`), au même point de passage.
     * Lecteur : `MoteurPieges::declencher()`, via un buff de potion.
     */
    public const FRANCHIT_FOSSES_REVELEES = 'franchit_fosses_revelees';

    /**
     * SOURIS FAMILIÈRE (*The Crypt of Perpetual Darkness*, G1798 p. 9 note B ; quête 5 p. 15 note C) : « A hero can
     * release the mouse in front of any closed door in any quest to receive a telepathic message about what
     * monsters and furniture lie behind the door (if any). When the mouse is used once in this way, it scurries
     * off. » — la porte NE S'OUVRE PAS, et les monstres ne se réveillent pas : la salle derrière se découvre
     * (brouillard levé pour cette salle seulement) et se décrit au journal. Charge UNIQUE, totale pour la
     * campagne (`objets.effet.charges` : une ligne d'inventaire, jamais rechargée).
     * Précédent : la Bénédiction de l'Oracle (`ResolveurTour::resoudreOracleSalle()`), dont la révélation
     * SANS ouverture est le même chemin — avec cette différence écrite : l'Oracle réveille les dormants (`revelerSalle`),
     * la souris ne les réveille pas.
     * Lecteur : `App\Partie\ResolveurTour::resoudreLacherSouris()`, offerte par `MenuMoteur` (type `lacher_souris`).
     */
    public const LACHER_DERRIERE_PORTE = 'lacher_derriere_porte';

    /**
     * Cases de déplacement en PLUS, SANS condition de boîte — « You may also
     * add 2 squares to your movement roll » (*Bracers of the Wild*, p. 50).
     *
     * ⚠ Distinct de `BONUS_DEPLACEMENT_PORTE`, qui ne vaut que dans une quête
     * `horreur_des_glaces` (la carte des Raquettes le dit) : la carte des
     * Bracers n'a pas de clause de lieu. Les deux se SOMMENT si un héros porte
     * les deux pièces. Lecteur : `Partie\Equipement::bonusDeplacementActif()`,
     * le même point de passage que celui des Raquettes.
     */
    public const BONUS_DEPLACEMENT_INCONDITIONNEL = 'bonus_deplacement_inconditionnel';

    /**
     * Dés d'attaque en PLUS sur les attaques d'une arme qui n'est PAS à
     * distance — *Girdle of Might* : « 1 additional Attack die on all
     * non-ranged weapon attacks » (p. 50).
     *
     * ⚠ C'est la ARME qui décide, pas la distance de la cible : une arme
     * `portee: distance` n'en profite jamais (même collée à sa cible), et une
     * arme jetée non plus (un lancer est une attaque à distance). Les mains
     * nues ne sont pas « une attaque d'arme ». Lecteur : `Equipement::
     * desAttaqueAvec()` — le calcul des dés PAR ARME, que lisent à la fois la
     * colonne `des_attaque`, le menu d'attaque et `ResolveurTour::frapper()`.
     */
    public const DES_ATTAQUE_AU_CONTACT = 'des_attaque_au_contact';

    /**
     * Appelle un ALLIÉ — *Fangwarden Armlet* : « call forth a Raptor animal
     * ally. If the Raptor is defeated, the armlet's power goes dormant. Its
     * power replenishes if the hero completes two quests without its
     * assistance. » Valeur structurée : `{mercenaire: nom de la fiche d'allié,
     * dormance_quetes: N}`.
     *
     * La cadence « once per quest » est dite par `frequence` (la fenêtre
     * d'usage), la DORMANCE par `inventaire.quetes_avant_reveil` — deux états
     * distincts : le Raptor survivant ne dort pas, il est simplement rappelé à
     * chaque quête. L'allié est joué par son joueur comme tout allié
     * (`recruteur_personnage_id`) et ne survit pas à la quête
     * (`groupe_mercenaires.invoque_par_objet_id`).
     * Lecteurs : `MenuMoteur::objetsDeMateriel()` (l'offre), `ResolveurTour::
     * resoudreArtefactActivable()` (la pose) et `App\Partie\AlliesInvoques`
     * (la dormance, le réveil, la purge de fin de quête).
     */
    public const APPELLE_ALLIE = 'appelle_allie';

    /**
     * Valeur marchande ENTIÈRE d'un trésor — « can be sold for 75 gold coins »
     * (*Emerald Heart of Delthrak*), « is worth 50 gold coins » (*Ancient
     * Dwarven Relic*). Le marché rachète ordinairement à 50 % du prix : un
     * trésor-valeur dit sa valeur, et c'est elle que la revente verse.
     * Lecteur : `PhaseMarche::reventePour()` — le SEUL point de passage de la
     * revente (le panier et l'inventaire vendable le relisent tous les deux).
     */
    public const VALEUR_MARCHANDE = 'valeur_marchande';

    /**
     * Carte de TRÉSOR SANS PRIX — la potion que le deck de fouille donne et dont
     * la carte n'imprime aucun prix (*Heroic Brew*, *Potion of Strength*,
     * *Potion of Defense* : `reference/16` §7.4). Elle n'est NI à l'étal NI
     * revendable — « On ne peut pas vendre les potions qu'on trouve dans les
     * trésors » (René, 2026-10-16). Son `prix_base` reste un chiffre de projet :
     * il sert à la rareté et aux classements internes, jamais à une transaction.
     * Pas `rarete: unique`, qui veut dire « artefact » partout ailleurs.
     * Lecteur : `PhaseMarche::estHorsMarche()` — l'étal (`ouvrir()`), la liste
     * vendable (`inventaireVendable()`) et la revente (`motifRefusVente()`).
     * N'empêche ni la fouille ni la boisson : la potion reste trouvable et utilisable.
     */
    public const HORS_MARCHE = 'hors_marche';

    /**
     * OBJET DE QUÊTE (Mage of the Mirror, F7539 p. 6, « Brass Key » : « used to open a portcullis in several quests ») : il quitte
     * le sac à la FIN de la quête, victoire ou échec — une clé ne sert qu'à la carte où elle a été trouvée. Lu par un seul point,
     * `Equipement::purgerObjetsDeQuete()`, appelé par `ResolveurTour::terminerQuete()` et `echouerQuete()`.
     */
    public const OBJET_DE_QUETE = 'objet_de_quete';

    /**
     * RESPIRER SOUS L'EAU (lot E2, *Spirit Queen's Torment* q. 11 A : « An orb allows the hero to breathe underwater ») : le
     * héros qui porte l'objet (au sac compris) ne retient pas son souffle. Seul lecteur : `Classique\Apnee::respire()`, au
     * début du tour d'une quête construite à `regles.apnee`.
     */
    public const RESPIRE_SOUS_L_EAU = 'respire_sous_l_eau';

    /**
     * PROTECTION CONTRE LA FOURNAISE (lot E2, *Spirit Queen's Torment* q. 13 B : « A vial protects a hero from the next 2 Body
     * Points of damage they would take from a furnace ») : chaque point de dégâts d'une salle dangereuse dépense une CHARGE
     * de la pièce (`effet.charges`, `MoteurCharges`) au lieu du Corps. Seul lecteur : `ResolveurTour::salleDangereuseFrappe()`.
     */
    public const PROTECTION_SALLE_DANGEREUSE = 'protection_salle_dangereuse';

    /**
     * Récupère UN sort de héros ou UNE compétence déjà utilisés —
     * *Potion of Elder Wisdom* : « recover any 1 hero spell or skill you have
     * used ». Le buveur reçoit d'abord le premier sort épuisé, à défaut la
     * première compétence « une fois par quête » dépensée — même parti que la
     * Potion de rappel : aucun choix exposé au joueur (le menu n'a pas de
     * sous-liste de sorts), le moteur prend le premier. Rien à récupérer : la
     * potion n'est pas offerte, et le résolveur refuse.
     * Lecteur : `MoteurPotions::boire()` (et `MoteurPotions::offrable()`).
     */
    public const RECUPERE_SORT_OU_COMPETENCE = 'recupere_sort_ou_competence';

    /**
     * Une seule potion de ce type PAR HÉROS ET PAR QUÊTE — « A hero may only
     * use one of these potions per quest » (*Potion of Elder Wisdom*). À ne pas
     * confondre avec `UNE_PAR_TOUR` (une fenêtre d'un tour) ni avec `frequence`
     * (fenêtre par EXEMPLAIRE : une pile de potions n'est qu'une ligne, mais un
     * second flacon trouvé plus tard en serait une autre). Compteur : celui des
     * compétences (`etat_personnage_quete.capacites_utilisees`), il naît vide
     * avec la quête. Lecteur : `MoteurPotions::boire()` / `offrable()`.
     */
    public const UNE_PAR_QUETE = 'une_par_quete';

    /**
     * INAMOVIBLE une fois PORTÉE (*Talisman du Savoir maudit*, Prophecy of Telor p. 10 : « The bearer cannot remove the
     * talisman. If they try, […] Lose 1 Body Point. »). Équipée, la pièce ne quitte plus son emplacement : ni rangée,
     * ni donnée, ni jetée, ni vendue, ni échangée, ni transmutée, ni abandonnée aux sables, et un autre objet ne prend
     * pas son emplacement. Dans le sac, elle reste un objet ordinaire (on peut la refuser avant de la porter). Un seul
     * prédicat, `Equipement::retirable()`, est lu par le menu ET par chaque résolveur : le menu n'offre jamais ce que
     * le résolveur refuse. Écart au livret, écrit : la pénalité d'1 PV pour une tentative devient inatteignable.
     * Lu sur la pièce elle-même (`LUES_SUR_UNE_PIECE`).
     */
    public const INAMOVIBLE = 'inamovible';

    /**
     * FARDEAU DU PORTEUR — ancrage GÉNÉRIQUE « objet porté, début du tour du porteur » (Talisman du Savoir maudit,
     * Prophecy of Telor p. 10 : « At the beginning of each of the bearer's turns, they roll 2 red dice. If the total roll
     * is equal to or greater than the bearer's current Mind Points, nothing happens. If the total roll result is less than
     * the bearer's current Mind Points, they […] lose 1 Body Point. The bearer adds 1 point to their roll total for each
     * hero in the same room or corridor as them when the roll is made, and 2 points to their total for each hero adjacent
     * to them. »). Premier déclencheur AUTOMATIQUE par tour lié à un objet porté du moteur.
     *
     * Valeur : `FARDEAU_PARAMETRES` (vocabulaire fermé, testé). Lu par `MoteurFardeau::debutDeTour()`, appelé depuis le
     * menu du porteur (même crochet que le voile d'ombre). Une fois par tour : marqueur durable dans `capacites_tour`.
     * Un porteur tombé ne lance pas. Compagnon « adjacent » = contact orthogonal (`Grille::sontAdjacentes()`).
     */
    public const FARDEAU_DEBUT_DE_TOUR = 'fardeau_debut_de_tour';

    /** Les seuls paramètres de `FARDEAU_DEBUT_DE_TOUR`. Un paramètre inconnu est une faute de catalogue. */
    public const FARDEAU_PARAMETRES = ['des', 'perte_pv_body', 'compagnon_meme_zone', 'compagnon_adjacent'];

    /**
     * SORTS DE DREAD DU PORTEUR — le porteur LANCE des sorts du MJ sur les monstres (Talisman du Savoir maudit, Prophecy
     * of Telor p. 10 : « The bearer of the talisman knows two Dread spells: Lightning Bolt and Firestorm. Each time the
     * hero casts one of these spells, they gain 1 Mind Point. Each spell may only be cast once per quest. »).
     *
     * Valeur : la LISTE des NOMS de sorts de Dread (`SortDreadSeeder`), jamais leurs effets : chaque effet est lu au
     * catalogue par `SortsDreadPorteur` et `ResolveurTour::resoudreSortDreadPorteur()`. Une fois par quête et par sort
     * (compteur `capacites_utilisees`, durable), +1 PV de Mind à chaque lancer, plafonné au maximum du porteur.
     */
    public const SORTS_DREAD_PORTEUR = 'sorts_dread_porteur';

    // ------------------------------------------------------------------- ---

    /**
     * Toutes les clés qu'un `objets.effet` peut porter. Toute autre est un bug
     * de catalogue : `ObjetsFonctionnelsTest` casse dessus.
     *
     * @return list<string>
     */
    public static function toutes(): array
    {
        return [...self::ACTIVES, ...array_keys(self::INERTES)];
    }

    /**
     * Clés effectivement APPLIQUÉES par le moteur — chacune a un lecteur nommé
     * dans son docbloc ci-dessus.
     *
     * @var list<string>
     */
    public const ACTIVES = [
        self::TIRAGE_DE_COMBAT,
        self::PERTE_PV_BODY,
        self::TIRAGE_POTION,
        self::DES_ATTAQUE,
        self::DES_DEFENSE,
        self::ATTAQUE_DIAGONALE,
        self::PORTEE,
        self::INUTILISABLE_ADJACENT,
        self::JETABLE,
        self::DEUX_MAINS,
        self::INCOMPATIBLE_DEUX_MAINS,
        self::DEPLACEMENT_SANS_D6,
        self::BONUS_DEPLACEMENT_PORTE,
        self::ANNULE_GLACE_GLISSANTE,
        self::VISION_NOCTURNE,
        self::DEGATS_FIXES,
        self::ANNULE_BOUCLIERS_DEFENSE,
        self::RELANCE_DE_ATTAQUE_RATE,
        self::ANNULE_MALUS_DEPLACEMENT,
        self::IGNORE_PREMIER_ETAT_DU_COMBAT,
        self::ACTIVABLE,
        self::CIBLE,
        self::COUT,
        self::FRANCHIT_MUR,
        self::FRANCHIT_FIGURES,
        self::SAUTE_TOUR,
        self::RESISTANCE,
        self::IGNORE_DEFENSE_MONSTRE,
        self::RELEVE,
        self::FREQUENCE,
        self::SOIN_SOURCE,
        self::BONUS_DES_RESISTANCE_MENTALE,
        self::PLANCHER_PV,
        self::DES_ATTAQUE_CONTRE,
        self::ATTAQUE_DOUBLE_CONTRE,
        self::BONUS_PV_BODY_MAX,
        self::BONUS_PV_MIND_MAX,
        self::CHARGES,
        self::DEGATS_SAUF_BOUCLIER_NOIR,
        self::IMMUNITE_DEGAT,
        self::ABSORBE_DEGATS_MIND,
        self::IMMUNITE_SORTS_NOMMES,
        self::REDUIT_DEGATS_DE_SORT,
        self::RESTAURE_SORTS,
        self::SECOND_SORT_PAR_TOUR,
        self::SORT_NON_EPUISE,
        self::PERMET_DESAMORCAGE,
        self::DETRUIT_GLYPHE,
        self::TUE_CREATURES,
        self::POSE_CHAUSSE_TRAPPES,
        self::ENFUME_MONSTRE_ADJACENT,
        self::COMPTE_COMME_ARME,
        self::EST_UNE,
        self::SOIN_PV_BODY,
        self::SOIN_PV_BODY_DE,
        self::SOIN_PV_MIND,
        self::BONUS_DES_ATTAQUE,
        self::BONUS_DES_BODY,
        self::BONUS_DES_DEFENSE,
        self::ATTAQUE_SUPPLEMENTAIRE,
        self::CONDITION_APPLIQUEE,
        self::RETIRE_CONDITION,
        self::RELANCE_DES_ATTAQUE,
        self::MULTIPLICATEUR_DEGATS,
        self::BONUS_DEPLACEMENT,
        self::SAUT_FOSSE_AUTOMATIQUE,
        self::DEPLACEMENT_MULTIPLIE,
        self::REVELE_PIEGES_ET_PORTES_EN_VUE,
        self::RESTAURE_JAUGES_DEPART,
        self::UNE_PAR_TOUR,
        self::DUREE,
        self::SORT_ID,
        self::RELANCE_DES_ATTAQUE_SUR_FACE,
        self::SAUT_PIEGE_DE_COMBAT,
        self::DE_DEPLACEMENT_SUPPLEMENTAIRE,
        self::USURE_SUR_DES_IDENTIQUES,
        self::RAMENE_HEROS_AU_DEPART,
        self::CONTROLE_MONSTRES,
        self::RELANCE_ATTAQUE_MONSTRE,
        self::REFLET_SORT_DREAD,
        self::INVOQUE_SQUELETTES_HEARTHKIN,
        self::DEPLACEMENT_FIXE,
        self::ANNULE_PROCHAIN_SORT_DEGATS,
        self::TRANSMUTE_EQUIPEMENT_EN_OR,
        self::RABAIS_RECRUTEMENT_MERCENAIRE,
        self::RECRUTEMENTS_A_RABAIS,
        // Jungles of Delthrak — le butin (2026-10-09).
        self::FRANCHIT_MOBILIER,
        self::IGNORE_TERRAIN_ENTRAVANT,
        self::FRANCHIT_FOSSES_REVELEES,
        self::BONUS_DEPLACEMENT_INCONDITIONNEL,
        self::LACHER_DERRIERE_PORTE,
        self::DES_ATTAQUE_AU_CONTACT,
        self::APPELLE_ALLIE,
        self::VALEUR_MARCHANDE,
        self::HORS_MARCHE,
        self::OBJET_DE_QUETE,
        // Lot E2 (*Spirit Queen's Torment* q. 11) : l'Orbe bleue — `Classique\Apnee::respire()`.
        self::RESPIRE_SOUS_L_EAU,
        // Lot E2 (*Spirit Queen's Torment* q. 13) : la Fiole d'onguent — `ResolveurTour::salleDangereuseFrappe()`.
        self::PROTECTION_SALLE_DANGEREUSE,
        self::RECUPERE_SORT_OU_COMPETENCE,
        self::UNE_PAR_QUETE,
        // Malédiction du Talisman du Savoir maudit (Prophecy of Telor, 2026-10-29).
        self::INAMOVIBLE,
        self::FARDEAU_DEBUT_DE_TOUR,
        self::SORTS_DREAD_PORTEUR,
    ];

    /**
     * Clés SANS lecteur, tolérées en connaissance de cause : pur affichage ou
     * doublon d'une autorité qui vit ailleurs. Chaque entrée dit pourquoi —
     * une clé inerte non justifiée est une clé décorative, donc une règle
     * annoncée au joueur et jamais appliquée.
     *
     * @var array<string, string>
     */
    public const INERTES = [
        self::SORT_NOM => 'Libellé de confort : le nom du sort double déjà celui du parchemin.',
        self::DIFFICULTE_NON_LANCEUR => 'Copie d\'affichage ; ResolveurTour roule contre sorts.difficulte_parchemin.',
    ];

    /**
     * Clés qu'un LECTEUR lit sur `objets.effet` d'une ARME ou d'une ARMURE
     * elle-même : équipée, tenue pour frapper, ou activée (un buff qui relit
     * l'objet source compte — c'est ainsi que `ignore_defense_monstre` ou
     * `franchit_mur` vivent sur une pièce). Une clé de pièce ABSENTE de cette
     * liste est décorative SUR LA PIÈCE, même si elle est lue ailleurs :
     * `bonus_des_defense` se lit sur les améliorations de Forge, les potions et
     * les talents, jamais sur une pièce — la Cuirasse de Peau de Dragon le portait
     * et ne gagnait pas son dé (défense 2 → 2, 2026-10-09).
     *
     * `ObjetsFonctionnelsTest` tient cette liste dans les DEUX sens : chaque clé
     * est active, et chaque pièce ne porte que des clés d'ici. Ajouter une clé à
     * une arme ou une armure oblige donc à dire qui la lit SUR la pièce.
     *
     * @var list<string>
     */
    public const LUES_SUR_UNE_PIECE = [
        // Attaque et frappe (arme)
        self::DES_ATTAQUE, self::DES_ATTAQUE_CONTRE, self::ATTAQUE_DIAGONALE,
        self::ATTAQUE_DOUBLE_CONTRE, self::DEGATS_FIXES, self::DEGATS_SAUF_BOUCLIER_NOIR,
        self::DEUX_MAINS, self::EST_UNE, self::IGNORE_DEFENSE_MONSTRE,
        self::INUTILISABLE_ADJACENT, self::JETABLE, self::PORTEE,
        self::RELANCE_DES_ATTAQUE, self::RELANCE_DES_ATTAQUE_SUR_FACE,
        // Défense, jauges, déplacement, réactions (armure, talisman, bottes)
        self::DES_DEFENSE, self::DES_ATTAQUE_AU_CONTACT, self::DE_DEPLACEMENT_SUPPLEMENTAIRE,
        self::DEPLACEMENT_FIXE, self::DEPLACEMENT_SANS_D6, self::ANNULE_GLACE_GLISSANTE, self::VISION_NOCTURNE,
        self::BONUS_DEPLACEMENT_INCONDITIONNEL, self::BONUS_DEPLACEMENT_PORTE,
        self::BONUS_DES_RESISTANCE_MENTALE, self::BONUS_PV_BODY_MAX, self::BONUS_PV_MIND_MAX,
        self::INCOMPATIBLE_DEUX_MAINS, self::IMMUNITE_DEGAT, self::ABSORBE_DEGATS_MIND,
        self::IMMUNITE_SORTS_NOMMES, self::REDUIT_DEGATS_DE_SORT,
        self::PLANCHER_PV, self::REFLET_SORT_DREAD, self::RELANCE_ATTAQUE_MONSTRE,
        self::SAUT_PIEGE_DE_COMBAT, self::SECOND_SORT_PAR_TOUR, self::SORT_NON_EPUISE,
        self::SOIN_PV_BODY, self::IGNORE_TERRAIN_ENTRAVANT, self::FRANCHIT_MOBILIER,
        self::USURE_SUR_DES_IDENTIQUES,
        // Mouvements et effets lus sur l'objet source d'un buff ou d'une activation
        self::FRANCHIT_FIGURES, self::FRANCHIT_MUR, self::RESISTANCE,
        self::SAUTE_TOUR, self::CONTROLE_MONSTRES, self::RAMENE_HEROS_AU_DEPART,
        self::APPELLE_ALLIE,
        // Mots-clés d'activation et de charge (toute pièce qui s'utilise)
        self::ACTIVABLE, self::CIBLE, self::CONDITION_APPLIQUEE, self::COUT,
        self::DUREE, self::FREQUENCE, self::CHARGES,
        // Malédiction portée (lue sur la pièce équipée).
        self::INAMOVIBLE, self::FARDEAU_DEBUT_DE_TOUR, self::SORTS_DREAD_PORTEUR,
        // Catalogue (lot E4, 2026-11-28) : une pièce sans prix imprimé ne se revend pas, et ne s'étale pas — lu sur l'objet lui-même
        // par `PhaseMarche::estHorsMarche()`. La Cotte de mailles elfique, armure sans prix, en porte un.
        self::HORS_MARCHE,
    ];

    /** Cette clé est-elle appliquée par le moteur ? */
    public static function estActive(string $cle): bool
    {
        return in_array($cle, self::ACTIVES, true);
    }

    /** Cette clé est-elle connue (active ou inerte assumée) ? */
    public static function estConnue(string $cle): bool
    {
        return self::estActive($cle) || array_key_exists($cle, self::INERTES);
    }

    // ------------------------------------------------------------------
    // AFFICHAGE — ce que le joueur lit d'une pièce (René, 2026-09-04)
    // ------------------------------------------------------------------

    /**
     * Libellé lisible de chaque mot-clé, `%s` recevant la valeur portée.
     *
     * ⚠ Le vocabulaire d'affichage vit CÔTÉ SERVEUR, et c'est une leçon déjà
     * payée : `store/game.js` tenait sa propre table pour les talents, keyée sur
     * des noms de colonne, si bien qu'un `effet` de compétence ne produisait
     * AUCUNE puce — tous les talents s'affichaient sans un chiffre et personne
     * ne l'avait remarqué. Une table côté client dérive de la donnée qu'elle
     * décrit ; celle-ci est confrontée au catalogue par un test.
     *
     * ⚠ Un objet n'a PAS de description écrite à la main — son `effet` est la
     * seule source de vérité sur ce qu'il fait. Ces libellés ne le paraphrasent
     * donc pas : ils le TRADUISENT, exactement comme `MotsClesTalent::avantage()`
     * dérive l'avantage d'un nœud au lieu de le laisser saisir.
     *
     * @var array<string, string>
     */
    public const LIBELLES = [
        self::TIRAGE_DE_COMBAT => 'Effet tiré au dé de combat en la buvant',
        self::PERTE_PV_BODY => 'Fait perdre %s PV de Body à qui la boit',
        // Malédiction : le libellé dit la règle entière, pour que la carte la montre AVANT qu'on l'équipe.
        self::INAMOVIBLE => 'Une fois portée, ne peut plus être ni rangée, ni donnée, ni jetée, ni vendue, ni échangée',
        // Repli : `avantages()` rend cette clé à part (structurée) ; le libellé n'est là que pour le registre.
        self::FARDEAU_DEBUT_DE_TOUR => 'Au début de son tour, le porteur subit un jet de fardeau',
        self::SORTS_DREAD_PORTEUR => 'Lance une fois par quête des sorts du maître du donjon (repli : `avantages()` les nomme)',
        // --- Combat
        self::DES_ATTAQUE => '%s dé(s) d\'attaque',
        self::DES_DEFENSE => '%s dé(s) de défense',
        'bonus_des_attaque' => '+%s dé(s) d\'attaque',
        self::BONUS_DES_BODY => '+%s dé(s) au prochain jet de Body — le premier des deux, attaque ou jet, dépense la potion',
        'bonus_des_defense' => '+%s dé(s) de défense',
        'bonus_des_resistance_mentale' => '+%s dé(s) pour résister aux sorts du maître du donjon',
        self::ATTAQUE_DIAGONALE => 'Frappe en diagonale',
        self::DEGATS_FIXES => 'Inflige toujours %s PV',
        self::DES_ATTAQUE_CONTRE => 'Dés d\'attaque accrus contre certaines créatures',
        self::ATTAQUE_DOUBLE_CONTRE => 'Frappe deux fois contre : %s',
        'attaque_supplementaire' => 'Une attaque supplémentaire',
        'multiplicateur_degats' => 'Dégâts ×%s',
        'ignore_defense_monstre' => 'La cible ne peut pas parer',
        'relance_des_attaque' => 'Relance %s dé(s) d\'attaque raté(s)',
        'relance_des_attaque_sur_face' => 'Relance un dé selon la face obtenue',
        'relance_attaque_monstre' => 'Force l\'assaillant à relancer son attaque',
        self::DEGATS_SAUF_BOUCLIER_NOIR => 'Chaque flèche inflige %s PV, sauf si la cible tire un bouclier noir',
        // Libellé de repli : `avantages()` compose la phrase complète (nom de
        // l'allié, dormance) — *Fangwarden Armlet*, Jungles of Delthrak.
        self::APPELLE_ALLIE => 'Appelle un allié',
        'tue_creatures' => 'Tue instantanément : %s',
        'controle_monstres' => 'Enrôle une créature',
        self::INVOQUE_SQUELETTES_HEARTHKIN => 'Un Squelette Hearthkin apparaît pour chaque héros — le cor se brise',
        self::DES_ATTAQUE_AU_CONTACT => '+%s dé(s) d\'attaque avec une arme qui n\'est pas à distance',
        // --- Forge du Nain
        self::ANNULE_BOUCLIERS_DEFENSE => 'Annule %s bouclier(s) de la défense de la cible',
        self::RELANCE_DE_ATTAQUE_RATE => 'Relance %s dé(s) d\'attaque raté(s) — une fois par combat',
        self::ANNULE_MALUS_DEPLACEMENT => 'Le dé de déplacement compte à nouveau avec cette pièce',
        self::IGNORE_PREMIER_ETAT_DU_COMBAT => 'Ignore le premier état subi d\'un combat : %s',

        // --- Mains et port
        self::DEUX_MAINS => 'Se tient à deux mains',
        self::INCOMPATIBLE_DEUX_MAINS => 'Incompatible avec une arme à deux mains',
        self::JETABLE => 'Peut être lancée — et se perd',
        self::PORTEE => 'Portée : %s',
        self::INUTILISABLE_ADJACENT => 'Inutilisable au contact',
        self::DEPLACEMENT_SANS_D6 => 'Le dé de déplacement ne compte pas : avance de sa base seule',
        'compte_comme_arme' => 'Compte comme : %s',
        self::EST_UNE => 'Arme de type : %s',

        // --- Déplacement
        'bonus_deplacement' => '+%s de déplacement',
        self::BONUS_DEPLACEMENT_PORTE => '+%s de déplacement (quêtes glacées)',
        self::ANNULE_GLACE_GLISSANTE => 'Ignore la Glace glissante',
        self::DETRUIT_GLYPHE => 'Détruit un glyphe magique découvert, sans action — puis disparaît',
        self::VISION_NOCTURNE => 'Voit dans l\'obscurité, même magique',
        self::DEPLACEMENT_FIXE => 'Déplacement fixe de %s cases (aucun dé)',
        self::BONUS_DEPLACEMENT_INCONDITIONNEL => '+%s de déplacement',
        self::FRANCHIT_MOBILIER => 'Traverse le mobilier (sans s\'y arrêter)',
        self::IGNORE_TERRAIN_ENTRAVANT => 'Ignore le terrain gênant',
        self::FRANCHIT_FOSSES_REVELEES => 'Traverse les fosses déjà révélées',
        self::LACHER_DERRIERE_PORTE => 'Se lâche devant une porte fermée : révèle la salle derrière, sans l\'ouvrir',
        'de_deplacement_supplementaire' => '+%s dé de déplacement',
        'deplacement_multiplie' => 'Déplacement ×%s',
        'franchit_figures' => 'Traverse les figurines',
        'franchit_mur' => 'Traverse les murs',
        'saut_fosse_automatique' => 'Franchit les fosses sans jet',
        // ⚠ Confronté à la carte *Rabbit Boots* le 2026-09-16 : « roll anything but a
        // black shield on 1 combat die ». Le moteur lance bien ce dé
        // (`ResolveurTour`) ; seul le libellé disait « sans jet ».
        'saut_piege_de_combat' => 'Saute un piège découvert — échoue seulement sur un bouclier noir',
        // ⚠ *Ring of Return* : « returns ALL heroes that the ring wearer can see ».
        // Le moteur le fait (`ramenerAuDepart()`) ; le libellé n'en ramenait qu'un.
        'ramene_heros_au_depart' => 'Ramène à l\'entrée de la quête tous les héros que le porteur voit, lui compris',

        // --- Soins et jauges
        'soin_pv_body' => 'Rend %s PV de Body',
        'soin_pv_body_de' => 'Rend 1d%s PV de Body',
        'soin_pv_mind' => 'Rend %s PV de Mind',
        'restaure_jauges_depart' => 'Rend toutes les jauges au maximum',
        self::TRANSMUTE_EQUIPEMENT_EN_OR => 'Défausse une pièce d\'équipement contre %s pièces d\'or',
        self::RABAIS_RECRUTEMENT_MERCENAIRE => 'Remise de %s po sur chaque recrutement de mercenaire, entre deux quêtes (au hub)',
        self::RECRUTEMENTS_A_RABAIS => 'Jusqu\'à %s recrutement(s) de mercenaire à prix réduit',
        self::BONUS_PV_BODY_MAX => '+%s PV de Body maximum',
        self::BONUS_PV_MIND_MAX => '+%s PV de Mind maximum',
        // ⚠ Le jet de perte (5 ou 6) est câblé pour TOUT objet à plancher
        // (`MoteurReactions`) : il fait partie de ce que l'objet coûte.
        'plancher_pv' => 'Laisse 1 PV à son porteur quand il tombe à 0 — se consume sur 5 ou 6',
        'releve' => 'Remet un héros debout',
        'retire_condition' => 'Retire : %s',

        // --- Magie
        self::RESTAURE_SORTS => 'Rend %s sort(s) épuisé(s)',
        self::RECUPERE_SORT_OU_COMPETENCE => 'Rend un sort ou une compétence déjà utilisés',
        self::SECOND_SORT_PAR_TOUR => 'Un second sort, différent, par tour',
        self::SORT_NON_EPUISE => 'Le sort choisi au premier tour se lance deux fois',
        self::IMMUNITE_DEGAT => 'Immunise contre les dégâts de %s',
        self::ANNULE_PROCHAIN_SORT_DEGATS => 'Annule le prochain sort à dégâts subi',
        self::ABSORBE_DEGATS_MIND => 'Absorbe les dégâts de Mind, un point à la fois',
        self::IMMUNITE_SORTS_NOMMES => 'Immunise contre les sorts : %s',
        // Gabarit de repli seulement : `avantages()` rend cette clé structurée (« Réduit de N les dégâts de … »).
        self::REDUIT_DEGATS_DE_SORT => 'Réduit les dégâts de %s',
        'reflet_sort_dread' => 'Renvoie un sort du maître du donjon',
        self::SORT_ID => 'Lance un sort',

        // --- Terrain et utilitaires
        'pose_chausse_trappes' => 'Sème des chausse-trappes',
        'enfume_monstre_adjacent' => 'Enfume une créature au contact',
        'permet_desamorcage' => 'Permet de désamorcer un piège',
        'revele_pieges_et_portes_en_vue' => 'Révèle pièges et portes secrètes en vue',
        'saute_tour' => 'La cible passe son tour',
        'condition_appliquee' => 'Applique : %s',

        // --- Économie d'usage
        // ⚠ « puis l'objet se brise » (René, 2026-09-16) : un objet à charges
        // n'est plus inerte au sac, il est DÉTRUIT au dernier usage — et redevient
        // ainsi trouvable dans les coffres (`MoteurCharges::consommer()`).
        self::CHARGES => '%s utilisation(s), puis l\'objet se brise',
        'frequence' => 'Cadence : %s',
        'cout' => 'Coût : %s',
        'une_par_tour' => 'Une seule fois par tour',
        self::UNE_PAR_QUETE => 'Une seule par héros et par quête',
        self::VALEUR_MARCHANDE => 'Se revend %s pièces d\'or (valeur entière)',
        self::HORS_MARCHE => 'Carte de trésor sans prix : ni à l\'étal, ni revendable',
        self::OBJET_DE_QUETE => 'Objet de quête : retiré du sac à la fin de la quête',
        self::RESPIRE_SOUS_L_EAU => 'Permet de respirer sous l\'eau',
        self::PROTECTION_SALLE_DANGEREUSE => 'Absorbe les dégâts d\'une fournaise (une charge par point)',
        // ⚠ « S'active à volonté » précédait « Cadence : une fois par quête » sur
        // la même ligne. La clé dit seulement que l'objet se DÉCLENCHE.
        'activable' => 'Pouvoir à déclencher',
        'usure_sur_des_identiques' => 'S\'use sur un jet trop régulier',
        'cible' => 'Cible : %s',
        'duree' => 'Durée : %s',
        'resistance' => 'Résistance : %s',
    ];

    /**
     * Clés volontairement MUETTES à l'affichage : de la plomberie, pas une
     * règle que le joueur doive lire.
     *
     * ⚠ Elles sont listées plutôt qu'ignorées en silence — un test exige que
     * CHAQUE clé portée par un objet du catalogue soit soit traduite, soit
     * déclarée muette ici. Sans cela, la première clé ajoutée disparaîtrait de
     * la fiche sans que personne ne s'en aperçoive : c'est exactement ce qui est
     * arrivé aux talents.
     *
     * @var array<string, string>
     */
    public const MUETTES = [
        self::SORT_NOM => 'Le nom du sort est déjà celui du parchemin.',
        self::DIFFICULTE_NON_LANCEUR => 'Détail de résolution ; la fiche dit déjà « lance un sort ».',
        'soin_source' => 'Sert au calcul (soin du poison), pas à la lecture.',
    ];

    /**
     * Traduit l'`effet` d'une pièce en phrases lisibles, dans l'ordre du
     * catalogue.
     *
     * Rend une liste vide quand rien n'est traduisible — l'appelant affiche
     * alors la pièce sans puce plutôt qu'une ligne vide.
     *
     * @param  array<string, mixed>  $effet
     * @return list<string>
     */
    public static function avantages(array $effet, ?int $chargesRestantes = null): array
    {
        $lignes = [];

        foreach ($effet as $cle => $valeur) {
            // `$chargesRestantes` : le restant de CET exemplaire
            // (`MoteurCharges::restantes()`). Sans lui, le sac disait « 4
            // utilisation(s) » pour toujours — l'arc de Sylvan en avait 2
            // (René, 2026-09-25 : « je ne sais pas si le nombre devrait
            // descendre »). Le catalogue et le marché, qui décrivent une pièce
            // neuve, ne le passent pas.
            if ($cle === self::CHARGES && $chargesRestantes !== null && is_numeric($valeur)) {
                $lignes[] = self::accorder(
                    sprintf('%d utilisation(s) restante(s) sur %d, puis l\'objet se brise', $chargesRestantes, (int) $valeur),
                    $chargesRestantes,
                );

                continue;
            }

            // ⚠ La seule valeur STRUCTURÉE du vocabulaire (`{des, noms}`) : le
            // gabarit générique n'en pouvait dire que « contre certaines
            // créatures », quand le livret — avec sa propre table, retirée le
            // 2026-09-16 — écrivait « 4 dés contre Squelette, Zombie, Momie ».
            // La précision revient ici, au seul endroit qui traduit un effet.
            if ($cle === self::DES_ATTAQUE_CONTRE && is_array($valeur)
                && isset($valeur['des'], $valeur['noms']) && (array) $valeur['noms'] !== []) {
                $lignes[] = self::accorder(
                    sprintf('%s dé(s) d\'attaque contre %s', $valeur['des'], implode(', ', (array) $valeur['noms'])),
                    $valeur['des'],
                );

                continue;
            }

            // *Raven's Talon* : « reroll any 1 Attack die that lands on a black
            // shield ». Le gabarit générique disait « selon la face obtenue ».
            if ($cle === 'relance_des_attaque_sur_face' && is_array($valeur)
                && isset(self::FACES[(string) ($valeur['face'] ?? '')])) {
                $nombre = (int) ($valeur['nombre'] ?? 1);
                $lignes[] = self::accorder(
                    sprintf('Relance %d dé(s) d\'attaque tombé(s) sur %s', $nombre, self::FACES[(string) $valeur['face']]),
                    $nombre,
                );

                continue;
            }

            // *Fangwarden Armlet* : le nom de la fiche d'allié ET la dormance se
            // disent — « Raptor apprivoisé » seul cacherait la moitié de la carte.
            if ($cle === self::APPELLE_ALLIE && is_array($valeur) && ($valeur['mercenaire'] ?? '') !== '') {
                $quetes = (int) ($valeur['dormance_quetes'] ?? 0);
                $lignes[] = 'Appelle un allié : '.$valeur['mercenaire'];

                if ($quetes > 0) {
                    $lignes[] = self::accorder(
                        sprintf('Si l\'allié tombe, la puissance dort jusqu\'à %d quête(s) terminée(s)', $quetes),
                        $quetes,
                    );
                }

                continue;
            }

            // *Bone Wand* : « control ALL skeletons in one room for one turn ». Le
            // gabarit disait « une créature ».
            if ($cle === 'controle_monstres' && is_array($valeur) && ($valeur['nom_base'] ?? '') !== '') {
                $lignes[] = 'Commande pour un tour chaque '.$valeur['nom_base'].' de la salle';

                continue;
            }

            // ⚠ `cible: soi` est de la plomberie de MENU (pas de troisième niveau
            // de ciblage) : sur l'Anneau du Retour ou la Baguette d'Os, « Cible :
            // soi-même » contredisait l'effet, qui vise tous les héros vus ou
            // toute une salle. L'effet dit déjà sa portée ; la ligne se tait.
            if ($cle === 'cible' && (! empty($effet['ramene_heros_au_depart']) || ! empty($effet['controle_monstres']))) {
                continue;
            }

            // SORTS DE DREAD DU PORTEUR : les noms viennent du catalogue ; la carte dit lesquels AVANT qu'on la porte.
            if ($cle === self::SORTS_DREAD_PORTEUR && is_array($valeur) && $valeur !== []) {
                $lignes[] = 'Lance une fois par quête chacun de ces sorts du maître du donjon : '
                    .implode(', ', array_map('strval', $valeur)).' (+1 PV de Mind à chaque lancer)';

                continue;
            }

            // BRASSARD DE GLACE : « reduces the damage from an Ice Storm spell by 1 point » — le nombre ET le sort se disent.
            if ($cle === self::REDUIT_DEGATS_DE_SORT && is_array($valeur) && isset($valeur['sort'], $valeur['points'])) {
                $lignes[] = sprintf('Réduit de %d les dégâts de %s', (int) $valeur['points'], $valeur['sort']);

                continue;
            }

            // FARDEAU DU PORTEUR : la carte dit le jet entier AVANT qu'on la porte. Les nombres viennent du catalogue.
            if ($cle === self::FARDEAU_DEBUT_DE_TOUR && is_array($valeur)) {
                $lignes[] = sprintf(
                    'Au début de son tour, le porteur lance %d dés rouges : total sous son Mind actuel = %d PV de Body perdu',
                    (int) ($valeur['des'] ?? 0),
                    (int) ($valeur['perte_pv_body'] ?? 0),
                );
                $lignes[] = sprintf(
                    '+%d par compagnon dans sa salle ou son couloir, +%d par compagnon adjacent',
                    (int) ($valeur['compagnon_meme_zone'] ?? 0),
                    (int) ($valeur['compagnon_adjacent'] ?? 0),
                );

                continue;
            }

            $gabarit = self::LIBELLES[$cle] ?? null;

            if ($gabarit === null) {
                continue; // clé muette, ou inconnue : le test s'en charge
            }

            $lignes[] = self::accorder(
                str_contains($gabarit, '%s') ? sprintf($gabarit, self::lisible($valeur)) : $gabarit,
                $valeur,
            );
        }

        return $lignes;
    }

    /**
     * Accorde les pluriels marqués `(s)` sur la valeur portée.
     *
     * « 3 dé(s) d'attaque » se lit mal à la table. Un gabarit unique par
     * mot-clé reste préférable à deux (singulier/pluriel) qui finiraient par
     * diverger : c'est la marque `(s)` qui porte l'accord, résolue ici.
     */
    private static function accorder(string $texte, mixed $valeur): string
    {
        $pluriel = is_numeric($valeur) ? abs((float) $valeur) > 1 : is_array($valeur) && count($valeur) > 1;

        return str_replace('(s)', $pluriel ? 's' : '', $texte);
    }

    /**
     * Valeurs d'énumération rendues en français.
     *
     * ⚠ Sans cette table, `str_replace('_', ' ')` produisait « une fois par
     * quete » — un slug déguisé en phrase, accents perdus compris. Une valeur
     * absente d'ici retombe sur le remplacement générique, qui reste lisible.
     *
     * @var array<string, string>
     */
    /** Faces du dé de combat, pour les effets qui en nomment une. */
    private const FACES = [
        'crane' => 'un crâne',
        'bouclier_blanc' => 'un bouclier blanc',
        'bouclier_noir' => 'un bouclier noir',
    ];

    private const VALEURS = [
        'une_fois_par_quete' => 'une fois par quête',
        'une_fois_par_tour' => 'une fois par tour',
        // Forge du Nain (Cruelle, Gardée) : ni la quête ni le tour — le
        // troisième rythme, réarmé quand plus aucun monstre n'est en vue.
        'une_fois_par_combat' => 'une fois par combat',
        'prochaine_attaque' => 'prochaine attaque',
        'prochaine_defense' => 'prochaine défense',
        'premier_degat_subi' => 'premier dégât subi',
        'plus_de_monstre_en_vue' => 'plus aucun monstre en vue',
        // Lot E4 (*Crypt of Perpetual Darkness* q. 10 A) : l'huile d'immunité à l'acide tient toute la quête.
        'fin_de_quete' => 'fin de la quête',
        'fin_du_combat' => 'fin du combat',
        'prochain_tour' => 'prochain tour',
        'ce_tour' => 'ce tour',
        'prochain_deplacement' => 'prochain déplacement',
        'rupture_6_par_mind' => 'jet de rupture (un 6 libère)',
        'gratuit' => 'gratuit',
        'action' => "l'action du tour",
        'soi' => 'soi-même',
        'heros' => 'un héros',
        // 2026-09-11 : sans cette entrée, la ligne « Cible » d'une potion
        // adjacente serait tombée sur le remplacement générique — « heros
        // adjacent », l'exact slug-déguisé-en-phrase que cette table existe
        // pour éviter.
        // ⚠ « SOI OU un héros adjacent » (2026-09-16) : c'est ce que le moteur
        // entend (`MenuMoteur`, « le porteur OU un héros orthogonalement
        // adjacent »). « un héros adjacent » seul laissait croire qu'on ne peut
        // pas boire sa propre potion — lu tel quel dans le livret de jeu.
        'heros_adjacent' => 'soi ou un héros adjacent',
        'monstre' => 'un monstre',
        'contact' => 'au contact',
        'distance' => 'à distance',
        'feu' => 'feu',
        'froid' => 'froid',
        // Acide (Souffle Acide, Mare d'acide — chantier EXT-CRYPTE, 2026-10-23) : sans cette entrée,
        // une valeur `acide` tomberait sur le remplacement générique, « slug déguisé en phrase ».
        'acide' => 'acide',
        'poison' => 'poison',
    ];

    /**
     * Une valeur d'effet en texte : un tableau se lit comme une énumération,
     * un booléen n'apporte rien (le libellé porte déjà le sens), un mot à
     * souligné redevient une phrase.
     */
    private static function lisible(mixed $valeur): string
    {
        if (is_bool($valeur)) {
            return '';
        }

        if (is_array($valeur)) {
            $plat = array_filter($valeur, static fn ($v) => is_scalar($v));

            return $plat === []
                ? 'certaines créatures'
                : implode(', ', array_map(static fn ($v) => (string) $v, $plat));
        }

        $texte = (string) $valeur;

        return self::VALEURS[$texte] ?? str_replace('_', ' ', $texte);
    }
}
