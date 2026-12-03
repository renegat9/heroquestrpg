<?php

declare(strict_types=1);

namespace App\Partie;

use App\Engine\Des\DeRouge;
use App\Engine\MotsClesReactionMj;
use App\Engine\ReactionEffet;
use Illuminate\Support\Facades\Log;

/**
 * Formateur MÉCANIQUE du journal de combat (aucun LLM).
 *
 * Transforme le résultat d'un tour (App\Partie\ResolveurTour::resoudre) en
 * lignes courtes en français, diffusées à TOUTES les manettes via
 * App\Events\JournalCombatDiffuse. Comble le trou du « combat instantané » :
 * sans narration IA ni bark (table-only), un joueur de manette ne voyait que
 * ses PV bouger. Ce journal restitue attaques, dégâts, chutes, tours des
 * monstres/alliés et résultats de jets/fouilles — de façon purement dérivée
 * des payloads que le moteur journalise déjà. Les lignes d'attaque/sort portent
 * aussi le DÉTAIL DES DÉS (crânes touchés / boucliers parés — C1) quand le
 * payload les fournit, pour que chaque jet soit lisible sur la table.
 *
 * Chaque ligne : {texte, ton, des?}. `des` porte le JET qui a produit la ligne
 * — les deux volées et la face gagnante de chacune — pour que le fil serve
 * d'historique consultable (manette : ActionTab.vue). Le `ton` pilote
 * l'icône/couleur côté manette
 * (voir resources/js/components/manette/ActionTab.vue) :
 *  - `degats`  : un héros/allié inflige des dégâts
 *  - `mort`    : une cible est vaincue
 *  - `subit`   : un héros encaisse des dégâts
 *  - `chute`   : un héros tombe (0 PV)
 *  - `pare`    : attaque parée (0 dégât)
 *  - `succes` / `echec` : issue d'un jet
 *  - `tresor`  : butin de fouille (or, potion, artefact)
 *  - `info`    : déplacement, effet neutre
 */
final class JournalCombat
{
    use LignesEffetsAutomatiques;
    use LignesSorciersDuDread;
    use LignesSablesMouvants;
    use LignesFosseLongue;
    use LignesMaledictionLoup;

    /**
     * LE REGISTRE des types d'action que le moteur peut rendre (`'type' => …`
     * d'un payload journalisé ou retourné par le résolveur).
     *
     * `true` : `ligneType()` a une phrase pour ce type. Une CHAÎNE : le type est
     * muet **par choix écrit**, et la chaîne en donne la raison — jamais par
     * omission. C'est la cause racine du verdict Morcar 2026-10-09 §1 : le
     * `match` de `ligneType()` finissait par `default => []`, donc tout type
     * ajouté sans arm était MUET sans que rien ne l'écrive nulle part (un
     * « Charge » de boss, un monstre qui avance, un soin, un levier forcé…).
     * Désormais un type absent du registre est rendu par une ligne de repli ET
     * journalisé en avertissement, et `AnnoncesEffetsAutomatiquesTest` parcourt
     * les sources : tout `'type' => '…'` de `app/Partie` doit y figurer, et tout
     * type déclaré doit exister (un registre se teste DANS LES DEUX SENS).
     *
     * @var array<string, true|string>
     */
    public const TYPES = [
        // ---- Le héros agit
        'attaque' => true, 'attaque_balayee' => true, 'style' => true, 'rayon' => true,
        // Lot A (2026-10-23) : Hurlement / Mot de pouvoir (le monstre perd son tour), Flèche traversante (tir sur la ligne).
        'saute_tour_monstre' => true, 'tir_traversant' => true,
        'degat_differe' => true, 'braise' => true, 'deplacement' => true, 'jet' => true,
        'desamorcage' => true, 'franchissement' => true, 'sort' => true, 'parchemin' => true,
        'concentration' => true, 'sacrifice_sort' => true, 'soin_allie' => true,
        // MODE ARÈNE (lot T4) : une tuile trophée ramassée, une potion bue, un élan pris.
        'tresor_tournoi' => true,
        'trophee_ramasse' => true, 'trophee_potion' => true, 'trophee_elan' => true, 'trophee_combat' => true,
        'manoeuvre_solo' => true,
        'attaque_mvm' => true, 'attente_mvm' => true,
        // Tunnelier (nain·Mine, lot B) : l'effet du sort Traverser la Pierre, posé pour ce tour.
        'tunnelier' => true,
        // Mémoire parfaite (magicien, lot B) : son RÉSULTAT est un payload `concentration` (drapeau geste_libre),
        // annoncé sous ce type-là. Le type ne sert qu'à l'option de menu, qui n'est jamais journalisée.
        'memoire_parfaite' => 'Option de menu seule : le résultat est un payload « concentration » (geste_libre), déjà annoncé.',
        'liberer_entraves' => true, 'relever' => true, 'regain_corps' => true,
        'equiper' => true, 'desequiper' => true, 'usage_objet' => true, 'echanger' => true,
        'jeter' => true, 'attaque_mobilier' => true, 'fouille_tresor' => true,
        // DANGERS MOBILES AUTONOMES (2026-10-23) : rocher roulant et brume de la mort, tous jouent au tour du MJ.
        'danger_chute' => true, 'danger_roule' => true, 'danger_avance' => true, 'danger_detruit' => true, 'danger_sans_effet' => true,
        'fouille_mobilier' => true, 'boire_mare' => true, 'soin_cheminee' => true, 'detruire_par_action' => true,
        // SALLE DANGEREUSE (2026-10-23) : la forge des nains (fin de déplacement) et la fournaise (fin de tour) brûlent le
        // héros dans sa salle — annoncé par le tampon générique ; son désamorçage est une action du héros.
        'salle_dangereuse' => true, 'desamorcage_mobilier' => true,
        // PORTE À CONDITION (Kellar's Keep, 2026-10-23) : deux dés rouges contre le Corps de départ ou l'Esprit actuel.
        'forcer_porte_condition' => true,
        // GRILLE DE FER (Mage of the Mirror, 2026-10-29) : la même phrase que la porte à condition — elle dit le verrou (« la grille
        // de fer »), le total, la condition, et l'échec qui achève le tour.
        'forcer_grille' => true,
        // MÉTAMORPHE (Kellar's Keep, 2026-10-23) : le tirage fait à chaque mort — une nouvelle forme, ou la mort pour de bon.
        'metamorphe_tirage' => true,
        'actionner_levier' => true, 'forcer_porte_pierre' => true, 'ouvrir_porte' => true,
        'oracle_salle' => true, 'lacher_souris' => true, 'poussee' => true, 'briser_glace' => true,
        'detacher_rejetons' => true, 's_ecarter_du_bloc' => true, 'retraite' => true,
        'pousser_vent' => true,
        'sortie' => true, 'jet_en_attente' => true, 'reaction' => true, 'objet_detruit' => true,
        // Sables mouvants (F7539 p. 29) : le saut, l'abandon d'un objet, la sortie.
        'saut_sables' => true, 'defausse_sables' => true, 'sortie_sables' => true,
        // ANNEAU DE SORT (René, 2026-11-05) : le sort déclaré au premier tour — la table sait lequel reviendra.
        'anneau_de_sort' => true,
        // Fosse longue (F7539 p. 6) : se hisser hors du trou, un dé rouge. Le saut par le bout est un `franchissement`.
        'sortie_fosse' => true,
        // ---- Les pièges
        'piege_declenche' => true, 'piege_ignore' => true, 'piege_esquive' => true,
        // Descendre volontairement dans une fosse (2026-11-07) : le pas, puis la chute dite par `piegeDeclenche()`.
        'descente_fosse' => true,
        'piege_amorce' => true, 'piege_explosion' => true, 'piege_teleporte' => true,
        'piege_bourrasque' => true, 'piege_desarme_embrasement' => true,
        'pieges_detectes' => true, 'portes_secretes_revelees' => true,
        // ---- Les alliés et les captifs
        'attaque_allie' => true, 'deplacement_allie' => true, 'attente_allie' => true,
        'captif_libere' => true, 'captif_repris' => true, 'captif_perdu' => true, 'sbire_controle' => true,
        // ---- Les monstres
        'attaque_monstre' => true, 'deplacement_monstre' => true, 'repli_tireur' => true,
        'terrain_monstre' => true, 'monstre_saute_tour' => true, 'monstre_paralyse' => true,
        'monstre_endormi' => true, 'monstre_reveille' => true, 'monstre_enfume' => true,
        // Kellar's Keep lot C (2026-10-23) : l'éveil d'un adversaire qui dormait jusqu'à son déclencheur, et son
        // attaque de l'ESPRIT (Borokk, Bellthor) — `MoteurDormants`, `ResolveurTour::attaqueMindMonstre()`.
        'monstre_s_eveille' => true, 'attaque_mind_monstre' => true,
        'monstre_enchaine' => true, 'monstre_dans_l_ombre' => true, 'etreinte_maintenue' => true,
        'vol_draconique' => true, 'frappe_de_zone' => true, 'charge' => true,
        'capacite_dread' => true, 'spawn' => true, 'rejeton_accroche' => true,
        'regeneration' => true, 'vol_objet' => true, 'objet_perdu' => true, 'embuscade' => true,
        'actions_composites' => true,
        // ---- Le patron TOURELLE et les quatre adversaires nommés de Jungles of Delthrak (René,
        // 2026-10-15) : une figure qui paraît à la vue d'un héros et tire aussitôt (Dread Skull),
        // le Filet silencieux de la Deathspinner, le Souffle du Golem de Forge, la Vrille que le
        // Scion pose à chaque fin de tour. (Le tir de tourelle est une `attaque_monstre` de portée
        // `distance`, drapeau `tourelle` ; le sacrifice d'une Vrille, un `reaction_monstre`.)
        'apparition_a_la_vue' => true, 'filet_silencieux' => true, 'souffle_du_construit' => true,
        'vrille_posee' => true,
        // ---- Le MJ et ses sorts
        'sort_dread' => true, 'sort_dread_annule' => true, 'rupture_sort_dread' => true,
        'effet_dread' => true, 'effet_global_quete' => true, 'conditions_levees' => true,
        'tour_perdu' => true, 'heros_endormi' => true, 'possession_deplacement' => true,
        // Zargon joue un tour de plus : aucun héros (ni allié) ne peut agir à l'ouverture du round (gel, Étourdi,
        // loup). Émis par `ResolveurTour::rejouerPhaseMonstres()`, journalisé comme `tour_perdu`.
        'phase_rejouee' => true,
        'commandement_sans_effet' => true, 'commandement_sans_cible' => true,
        'commandement_deplacement' => true, 'commandement_attaque' => true,
        'ombre_decompte' => true, 'glace_dissipee' => true,
        // Fardeau du porteur (Talisman du Savoir maudit, Prophecy of Telor p. 10) : jet automatique au début du tour du
        // porteur, annoncé au fil et à la table (`MoteurFardeau::debutDeTour()`).
        'fardeau_porteur' => true,
        // Sort de Dread lancé par le porteur (Talisman du Savoir maudit, 2026-10-29) : `SortsDreadPorteur`, une action.
        'sort_dread_porteur' => true,
        // Against the Ogre Horde p. 10-11 : le gel de Mind Lock (tour perdu, carte rendue, libération),
        // sa fin à la mort du Sorcier, et les trois gestes du MJ avec un héros DOMINÉ.
        'verrou_mental_tour' => true, 'verrou_mental_leve' => true,
        'domination_deplacement' => true, 'domination_attaque' => true, 'domination_sort' => true,
        // The Mage of the Mirror (F7539 p. 10-11) : la malédiction du loup-garou — le jet de début de tour, le
        // loup qui marche et qui mord pendant le tour de Zargon, et le retour sous forme humaine.
        'malediction_jet' => true, 'loup_deplacement' => true, 'loup_attaque' => true, 'loup_reprend_forme' => true,
        // ---- Les faveurs
        'faveur_hold_the_line' => true, 'faveur_peacekeeper' => true,
        // ---- Ce qui S'ÉCOULE, S'ÉTEINT ou APPARAÎT sans qu'une action le retourne
        // (verdict Jungle 2026-10-10 §1) : fin d'une condition à durée ou d'un buff,
        // tic de poison/étreinte/rejeton/terrain, sort regagné, changement de forme
        // d'un boss, défense à usage unique d'un monstre, salle dévoilée, vote clos.
        'condition_terminee' => true, 'breuvage_dissipe' => true, 'saignement' => true, 'sort_regagne' => true,
        // La seconde frappe qu'un DÉPLACEMENT fait perdre (décision de René, 2026-10-22) : la phrase est décidée
        // par `ResolveurTour::perdreSecondeFrappeParDeplacement()`, rendue par `LignesEffetsAutomatiques`.
        'attaque_supplementaire_perdue' => true,
        'changement_phase' => true, 'reaction_monstre' => true, 'monstres_reveles' => true,
        'vote_resolu' => true,
        // MODE CLASSIQUE : la récompense d'une quête construite, versée aux bourses des héros.
        'recompense_quete' => true,
        // MODE CLASSIQUE : un héros quitte le donjon en personne, par l'escalier ou par la porte de sortie.
        'sortie_en_personne' => true,
        // LA PORTE DE SORTIE VERROUILLÉE (2026-11-20) : le jet raté d'un héros qui voulait passer.
        'sortie_verrouillee' => true,
        // PORTE À TÉLÉPORTATION (*Castle of Mystery*, 2026-11-20) : essayer d'ouvrir la porte téléporte le héros.
        'porte_teleporte' => true,
        // LE CAPTIF À ESCORTER (2026-11-20) : pas ramené vivant, la récompense de la quête n'est pas versée.
        'recompense_perdue' => true,
        // Lot E2 : le rebord de crevasse (F5815 q. 4 E).
        'crevasse' => true,
        // Lot E2 : le pont de corde (F9907 q. 15 C) — le dé rouge, glissé ou non.
        'pont_de_corde' => true,
        // Lot E2 : le relèvement (F9907 q. 4 E) — le gobelin vaincu se relève en Crâne putride.
        'relevement' => true,
        // Lot E2 : la glissade (G1798 q. 10 A) — jusqu'à la case X, ou percutée.
        'glissade' => true,
        // Lot E2 : le mur illusoire (G1504 q. 3 D) — touché, il se dissipe.
        'mur_illusoire' => true,
        // Lot E2 : le labyrinthe (G1504 q. 7) — les deux dés, puis la sortie choisie.
        'labyrinthe_jet' => true,
        'labyrinthe_sortie' => true,
        'labyrinthe_monstre' => true,
        // Lot E2 : les portails (First Light q. 2) — le héros, et le monstre qui les emprunte.
        'portail' => true,
        'portail_monstre' => true,
        // Lot E4 suite (*Rise of the Dread Moon* q. 7 G) : une figure d'une espèce que le miroir laisse passer, une fois qu'un héros
        // l'a franchi, ressort à l'autre bout (`Portails::voyageDuMonstre()`).
        'miroir_monstre' => true,
        // Lot E2 : la fouille d'un marqueur (First Light q. 1, les éclaireurs tombés) — les effets suivent, annoncés comme une note.
        'fouille_marqueur' => true,
        // Lot E4 : un objet clé volé, reposé sur sa case par le repaire des voleurs (Frozen Horror q. 10 K), repris par un héros.
        'objet_repris' => true,
        // Lot E2 : la bataille (First Light q. 6) — le guerrier choisi, chaque coup, et la fin.
        'bataille_diriger' => true,
        'bataille_coup' => true,
        'bataille_finie' => true,
        // Lot E2 : le passage secret d'un pas (First Light q. 8 D).
        'passage_d_un_pas' => true,
        // Lot E2 : la salle des morts et la relance de l'Esprit (First Light q. 10).
        'salle_des_morts' => true,
        'relance_esprit' => true,
        // Lot E2 : l'entrée par une porte secrète (First Light q. 9).
        'bonus_porte_secrete' => true,
        // Lot E2 : la planque (F6646 p. 7) — le dé rouge, puis sa répartition.
        'soin_planque' => true,
        'repartir_planque' => true,
        // Lot E2 : un héros déguisé au contact d'une figure endormie l'élimine sans bruit (F6646 q. 2 B, C).
        'retrait_au_contact' => true,
        // Lot E2 : les portes d'un livret (F6646 q. 3, q. 8 F).
        'porte_frappee' => true,
        // Lot E2 : l'Anneau de Festral jeté dans la Fosse (F9528 q. 8).
        'objet_jete' => true,
        // Lot E2 : les salles qui se lèvent au tour du MJ (F9528 q. 10).
        'salles_activees' => true,
        // Lot E2 (G0052 q. 6) : le porteur mené le long du chemin imposé, au début de son tour.
        'chemin_impose' => true,
        // Lot E2 (G0052 q. 10 G) : les sorts qui affectaient un héros se dissipent en entrant dans la salle sans magie.
        'magie_dissipee' => true,
        // Lot E2 (G0052 q. 13) : la Flamme de Zargon — le dé qui épargne ou consume la figure touchée.
        'flamme_de_zargon' => true,
        // Lot E2 (G0052 q. 3) : la quête à étages — l'étage suivant se pose.
        'etage' => true,
        // Lot E2 (G0052 q. 2 B) : une figure de la zone hors du plateau entre par sa case.
        'reserve_entree' => true,
        // Lot E2 (G0052 q. 9 C) : un héros saute de la galerie dans la salle en contrebas, et perd 1 point de Corps.
        'saut_contrebas' => true,
        // Lot TC4 : la vague suivante du tournoi (F9528 q. 1).
        'vague_tournoi' => true,
        // Lot E2 : le marché souterrain en pleine quête (F6646 p. 2).
        'acheter_etal' => true,
        'vendre_etal' => true,
        'ouvrir_etal' => 'Ouvrir l\'étal ne change rien au plateau : le menu du héros liste aussitôt ce qu\'il peut acheter et vendre.',
        'fermer_etal' => 'Refermer l\'étal ne change rien au plateau : le menu du héros reprend ses options.',
        'assaut_porte' => true,
        // MODE CLASSIQUE : un héros a poussé une FAUSSE porte de sortie — elle ne s'ouvre pas, il reste dans le donjon.
        'fausse_sortie' => true,
        // MODE CLASSIQUE : un héros qui attendait hors du plateau franchit la porte d'entrée.
        'entree_donjon' => true,
        // MODE HEROIC (lot H1) : un héros à terre prend le jeton crâne ; un héros qui le gardait meurt.
        'crane_pose' => true,
        'heros_mort' => true,
        // MODE HEROIC (lot H1b) : les affaires d'un mort ramassées par un compagnon.
        'depouille_ramassee' => true,
        // MODE CLASSIQUE : une note de quête vient de jouer (`NotesDeQuete`) — texte lu, or, objet, apparition, dégâts.
        'note_de_quete' => true,
        // MODE CLASSIQUE (lot K5j) : l'équipement confisqué au départ d'une quête.
        'confiscation' => true,
        // MODE CLASSIQUE (lot K5k) : la charge prise, ou lâchée par un porteur à terre.
        'charge_prise' => true,
        'charge_lachee' => true,
        // QUÊTE DOUBLE (lot K5p) : un héros emprunte le passage vers l'autre moitié.
        'passage_double' => true,
        // GLYPHES (lot K6) : découvert par une fouille, détruit par le parchemin ou au feu.
        'glyphe_decouvert' => true,
        'glyphe_detruit' => true,
        // DÉGUISEMENT (lot K6) : perdu par une arme, un sort, une armure, ou rendu.
        'deguisement_perdu' => true,
        // MERCENAIRES D'UNE CAMPAGNE (lot K6) : au départ d'une quête, renouvelé à moitié prix ou congédié.
        'mercenaire_retenu' => true,
        'mercenaire_congedie' => true,
        // RÉPUTATION (lot K6) : gagnée en fin de quête, dépensée (offre, embauche) ; une offre acceptée.
        'reputation' => true,
        'offre_prise' => true,
        // GESTES DE QUÊTE (lot E2, G0053 q. 7 D, 8 B) : l'action de l'auteur ; ses effets s'annoncent comme une note.
        'geste_de_quete' => true,
        // LE RAPPEL DE LA REINE (lot E2, G0053 q. 14 C) : un dé de combat, un bouclier ôte 1 point d'Esprit ; à 0, elle s'efface.
        'rappel_figure' => true,
        // L'APNÉE (lot E2, G0053 q. 11) : un tour de plus sans respirer, ou la noyade.
        'apnee' => true,
        // LE CAPTIF CACHÉ (lot E2, G0053 q. 5) : la recherche dans une salle — trouvé (il devient allié) ou non.
        'recherche_captif' => true,
        // L'INSUBSTANTIALITÉ (lot E2, G0053 q. 14) : un usage pris à son tour (la réaction s'annonce comme toute réaction).
        'insubstantiel' => true,
        // LE BARDE DE REMPLACEMENT (lot E2, G0053 p. 4) : il paraît dans la salle du héros mort.
        'barde_remplacant' => true,
        // ---- MUETS PAR CHOIX ÉCRIT — la raison est la valeur
        'attente' => 'Terminer le tour ne change rien sur le plateau : la manette rend déjà le tour suivant.',
        'action' => 'Option narrative (« continuer prudemment ») : aucun résultat mécanique à dire.',
        'reddition' => 'Dite par `reddition_monstre` de l\'action qui a achevé le monstre — la redire la doublerait à la reconnexion.',
        'porte_ouverte' => 'Écriture de journal seule : l\'action qui ouvre la porte (ouvrir_porte, levier, sort) la dit déjà.',
        'peacekeeper_quete' => 'Annoncé au hub par `EtatGroupe::annonceDeQuete()`, hors du fil de la quête.',
        // `faveur_hopekins` (tirage au hasard) n'est plus produit depuis le 2026-10-16 : le
        // joueur choisit son lieu au hub (entrée de journal `systeme`, action `visite_hopekins`,
        // rendue par la feuille de choix et la fiche). `EtatGroupe` lit encore les anciennes
        // lignes `faveur_hopekins` des groupes réels, mais aucun code n'en écrit.
        'mercenaire_entretien' => 'Annoncé au hub par `EtatGroupe::annonceDeQuete()`, hors du fil de la quête.',
    ];

    /**
     * Les types d'événement du journal que le REJEU (`journal_combat` de
     * `EtatGroupe`) relit. Il ne relisait que `combat` : or un sort de soin,
     * un levier, une fouille, un déplacement de monstre ou un sort de contrôle
     * du MJ sont journalisés `action` (ou `jet`) — un rafraîchissement du
     * téléphone ou une manette arrivée en retard ne voyait donc JAMAIS ces
     * lignes, et celles qu'il voyait portaient le mauvais acteur. Le formateur
     * est l'arbitre (`TYPES`) : un événement muet y rend simplement zéro ligne.
     */
    public const TYPES_EVENEMENT = ['combat', 'action', 'jet'];

    /**
     * Les phases qu'un résultat de tour peut contenir, dans l'ordre où elles se
     * jouent.
     *
     * ⚠ PUBLIQUES parce que {@see SceneDeTable} parcourt le MÊME résultat pour
     * en tirer les scènes de l'écran de table. Deux listes séparées dériveraient
     * au premier type de phase ajouté — et c'est exactement ce qui s'est produit
     * avec `pieges_declenches` (au pluriel), couvert d'un seul côté : un héros
     * tombait dans une fosse, perdait ses PV et n'avait pas une ligne.
     */
    public const PHASES = ['tour_allies', 'tour_monstres', 'tour_sbires'];

    /**
     * Les listes PLATES d'actions qu'un résultat porte à côté des phases :
     * l'ouverture d'un round sans monstre (`ouverture_de_tour` : captif repris, rupture d'un sort, relèvement…), les coups de corne du Minotaure (un héros qui finit
     * son tour à son contact), les MÉTÉORES de Qwindrak (une attaque de figure
     * déclenchée par l'action d'un héros, `MoteurMeteore`) et les annonces du
     * tampon générique (`TamponAnnonces`). Des listes que personne ne lisait —
     * leurs effets étaient publiés, journalisés, et affichés NULLE PART.
     */
    public const LISTES_PLATES = ['ouverture_de_tour', 'coups_de_corne', 'filets_silencieux', 'meteores', 'annonces_automatiques', 'tour_dangers'];

    /**
     * Les clés sous lesquelles un piège peut être IMBRIQUÉ dans une action : `declenchement`
     * (UN piège : coffre, désamorçage raté, franchissement raté) et deux LISTES de pièges
     * croisés en chemin — `pieges_esquives` (lianes esquivées) puis `pieges_declenches`.
     * Lues par {@see self::piegesCroises()}, jamais à la main : le fil et la scène de table
     * en avaient chacun leur liste, et l'esquive n'était que dans celle du fil.
     */
    public const CLES_PIEGE = ['declenchement', 'pieges_esquives', 'pieges_declenches'];

    /**
     * Les pièges imbriqués d'une action, à plat et dans l'ordre : le déclenchement unique,
     * puis les esquives, puis les déclenchements du chemin. UNIQUE point de passage de
     * cette lecture — le fil ({@see self::ligneAction()}) et l'écran de table
     * (`SceneDeTable::depuisAction()`) la partagent.
     *
     * Les esquives passent AVANT les déclenchements : elles n'arrêtent pas la course, un
     * piège qui blesse ou qui retient la clôt, il est donc toujours le dernier de son chemin.
     *
     * @param  array<string, mixed>  $a
     * @return list<array<string, mixed>>
     */
    public static function piegesCroises(array $a): array
    {
        $entrees = [];

        foreach (self::CLES_PIEGE as $cle) {
            $brut = $a[$cle] ?? null;

            if (! is_array($brut)) {
                continue;
            }

            // Un tableau ASSOCIATIF est UN piège ; une liste en porte plusieurs.
            foreach (array_is_list($brut) ? $brut : [$brut] as $piege) {
                if (is_array($piege)) {
                    $entrees[] = $piege;
                }
            }
        }

        return $entrees;
    }


    /**
     * Toutes les actions d'un résultat de tour, à plat et dans l'ordre : celle
     * du héros, puis celles des alliés, puis celles des monstres.
     *
     * Point de passage unique du parcours — voir {@see self::PHASES}.
     *
     * @param  array<string, mixed>  $resultat
     * @return list<array<string, mixed>>
     */
    public static function actionsDuTour(array $resultat): array
    {
        $actions = [$resultat];

        foreach (self::PHASES as $phase) {
            foreach ($resultat[$phase]['actions'] ?? [] as $action) {
                if (is_array($action)) {
                    $actions[] = $action;
                }
            }
        }

        // Round SANS monstre : `ouvrirNouveauTour()` n'a pas de phase de monstres où
        // ranger ses annonces, et les range dans cette liste plate. Personne ne la
        // lisait : une rupture de sort, un captif repris ou un héros relevé par la
        // Story étaient muets dans tout round où le groupe n'avait plus de monstre
        // (« un effet automatique que rien n'annonce est injouable »).
        foreach (self::LISTES_PLATES as $cle) {
            foreach ((array) ($resultat[$cle] ?? []) as $action) {
                if (is_array($action)) {
                    $actions[] = $action;
                }
            }
        }

        // DOMINATE (F9528 p. 10) : le MJ joue le héros dominé À LA SUITE du sort — chacune de ses actions
        // (marche, coup, sort) est une action comme une autre, dite par son propre arm et dessinée par sa
        // propre scène de table, avec LUI pour acteur. Étalées ICI, au parcours partagé par le fil et la
        // table : deux listes séparées dériveraient (c'est l'histoire de `PHASES`).
        $aplati = [];

        foreach ($actions as $action) {
            $aplati[] = $action;

            foreach ((array) ($action['resultats'] ?? []) as $r) {
                foreach ((array) (is_array($r) ? ($r['actions_domine'] ?? []) : []) as $domine) {
                    if (is_array($domine)) {
                        $aplati[] = $domine;
                    }
                }
            }
        }

        return $aplati;
    }

    /**
     * Le REJEU : les lignes de fil de plusieurs événements du journal, dans l'ordre.
     *
     * Point de passage unique de `EtatGroupe::journalCombat()` (reconnexion, joueur
     * arrivé en retard). Chaque élément est `[payload, nom de l'acteur]`.
     *
     * ⚠ DÉDOUBLONNAGE par contenu : un payload journalisé à part ET imbriqué dans
     * celui de son parent (le piège d'un déplacement, le coffre d'une fouille,
     * l'action jouée par l'embusqué) ne doit pas se dire deux fois. Un événement
     * dont le JSON figure tel quel dans celui d'un AUTRE événement de la fenêtre
     * est écarté — le parent le porte. Pas de liste de types à tenir à jour : la
     * règle s'applique à tout payload imbriqué présent comme à venir.
     *
     * @param  list<array{0: array<string, mixed>, 1: string}>  $evenements
     * @return list<array{texte: string, ton: string}>
     */
    public function depuisEvenements(array $evenements): array
    {
        $json = array_map(fn (array $e) => json_encode($e[0], JSON_UNESCAPED_UNICODE) ?: '', $evenements);
        $lignes = [];

        foreach ($evenements as $i => [$payload, $acteurNom]) {
            $imbrique = false;

            foreach ($json as $j => $autre) {
                if ($j !== $i && $json[$i] !== '' && strlen($autre) > strlen($json[$i]) && str_contains($autre, $json[$i])) {
                    $imbrique = true;
                    break;
                }
            }

            // Une annonce AUTONOME (changement de forme, défense à usage unique) que l'action
            // qui l'a provoquée porte DÉJÀ sous sa propre clé : le parent la dit, à sa place
            // dans le coup — la dire aussi ici la ferait lire deux fois, souvent avant le coup.
            if (! $imbrique && ($signature = $this->signatureDeDoublon($payload)) !== null) {
                foreach ($json as $j => $autre) {
                    if ($j !== $i && str_contains($autre, $signature)) {
                        $imbrique = true;
                        break;
                    }
                }
            }

            if ($imbrique) {
                continue;
            }

            foreach ($this->depuisResultat($payload, $acteurNom) as $ligne) {
                $lignes[] = $ligne;
            }
        }

        return $lignes;
    }

    /**
     * @param  array<string, mixed>  $resultat  résultat moteur d'un tour
     * @return list<array{texte: string, ton: string}>
     */
    public function depuisResultat(array $resultat, string $acteurNom): array
    {
        $lignes = [];

        // Les annonces du tampon générique (`TamponAnnonces`) que l'action du résultat porte
        // déjà sous sa propre clé (le changement de forme d'un boss) ne se disent pas deux fois.
        if (is_array($resultat['annonces_automatiques'] ?? null)) {
            $sans = $resultat;
            unset($sans['annonces_automatiques']);
            $reste = (string) json_encode($sans, JSON_UNESCAPED_UNICODE);

            $resultat['annonces_automatiques'] = array_values(array_filter(
                $resultat['annonces_automatiques'],
                fn ($x) => ! is_array($x) || ($signature = $this->signatureDeDoublon($x)) === null || ! str_contains($reste, $signature),
            ));
        }

        // Action du héros, puis tour des alliés scriptés (3.5), puis celui des
        // monstres (C2) — étalés. Le parcours est partagé avec SceneDeTable.
        foreach (self::actionsDuTour($resultat) as $action) {
            foreach ($this->ligneAction($action, $acteurNom) as $ligne) {
                $lignes[] = $ligne;
            }
        }

        // Un talent qui s'active tout seul se VOIT (2026-09-25) : `talents_declenches`
        // vit au SOMMET du résultat (App\Partie\AnnoncesTalents couvre l'action
        // du héros ET la phase des monstres qui a pu suivre dans le même appel
        // à `resoudre()`), donc ces lignes s'ajoutent en dernier plutôt que
        // d'être réparties par action — c'est la file du popup, pas l'ordre du
        // fil, qui compte ici.
        foreach ((array) ($resultat['talents_declenches'] ?? []) as $declenche) {
            if (is_array($declenche)) {
                $lignes[] = $this->ligneTalent($declenche);
            }
        }

        // Faveurs déclenchées pendant la résolution (Peacekeeper, App\Partie\
        // TamponFaveurs) : rendues par le même `ligneType()` que leur entrée de
        // journal, pour que le fil en direct et la reconnexion disent la même chose.
        foreach ((array) ($resultat['faveurs_declenchees'] ?? []) as $faveur) {
            if (is_array($faveur)) {
                foreach ($this->ligneType($faveur, $acteurNom) as $ligne) {
                    $lignes[] = $ligne;
                }
            }
        }

        // Effets GLOBAUX de quête annoncés au démarrage (`EffetsGlobauxQuete::annoncer()`) :
        // la même phrase au journal, à la reconnexion (`journal_combat`) et en direct.
        foreach ((array) ($resultat['effets_globaux_annonces'] ?? []) as $annonce) {
            if (is_array($annonce)) {
                foreach ($this->ligneType($annonce, $acteurNom) as $ligne) {
                    $lignes[] = $ligne;
                }
            }
        }

        // Charges dépensées (`charges_depensees`, App\Partie\TamponCharges) : ce
        // qu'il reste à l'objet, ou qu'il vient de se briser. Le fil n'en
        // savait rien — l'arc de Sylvan affichait « 4 » avec 2 flèches, et
        // « l'objet se brise » n'existait que dans l'historique (2026-09-25).
        foreach ((array) ($resultat['charges_depensees'] ?? []) as $c) {
            if (! is_array($c)) {
                continue;
            }

            $qui = ($c['objet'] ?? 'Un objet').' de '.($c['personnage'] ?? 'un héros');
            $n = (int) ($c['restantes'] ?? 0);

            $lignes[] = $this->info(! empty($c['detruit'])
                ? "{$qui} est épuisé et se brise"
                : "{$qui} : {$n} utilisation".($n > 1 ? 's' : '').' restante'.($n > 1 ? 's' : '').' sur '.(int) ($c['max'] ?? 0));
        }

        return $lignes;
    }

    /**
     * Une entrée de `talents_declenches` → la ligne `ton: "talent"` du
     * contrat (docs/contrat-api.md §« Un talent qui s'active tout seul se
     * VOIT »). C'est cette ligne, et elle seule, qui porte le popup : la table
     * l'affiche pour tout héros, la manette seulement pour le sien
     * (`talent.personnage_id`).
     *
     * @param  array<string, mixed>  $declenche
     * @return array{texte: string, ton: string, talent: array<string, mixed>}
     */
    private function ligneTalent(array $declenche): array
    {
        $heros = (string) ($declenche['heros'] ?? 'Un héros');
        $talent = (string) ($declenche['talent'] ?? 'Un talent');
        $effet = (string) ($declenche['effet'] ?? '');

        return [
            'texte' => "{$talent} — {$heros} : {$effet}",
            'ton' => 'talent',
            'talent' => [
                'personnage_id' => (int) ($declenche['personnage_id'] ?? 0),
                'heros' => $heros,
                'nom' => $talent,
                'icone' => (string) ($declenche['icone'] ?? 'hub'),
                'effet' => $effet,
            ],
        ];
    }

    /**
     * Une action (héros, allié ou monstre) → 0..2 lignes.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function ligneAction(array $a, string $acteurNom): array
    {
        $lignes = $this->ligneType($a, $acteurNom);

        // Pièges IMBRIQUÉS — `declenchement` (coffre piégé, désamorçage raté, franchissement
        // raté : aucun de ces payloads n'affichait quoi que ce soit, le héros perdait des PV
        // sans la moindre ligne), puis ceux marchés PENDANT un déplacement, qui arrivent sous
        // des clés DIFFÉRENTES et au PLURIEL (un chemin pouvant en croiser plusieurs : un héros
        // tombait dans une fosse, perdait ses PV et se retrouvait immobilisé sans une seule
        // ligne au fil — test de jeu 2026-08-05, Krogar, Fosse en 25,42, −1 PV muet).
        // ⚠ Les ESQUIVES (`pieges_esquives`, lianes sur un bouclier) viennent avant les
        // déclenchements : elles vivaient dans une liste que RIEN ne lisait — le héros
        // esquivait, le piège devenait connu de tous, et le fil ne disait pas un mot (partie
        // du 2026-10-10). Le test d'esquive appelait `depuisResultat()` sur l'entrée SEULE et
        // passait ; c'est le déplacement entier qu'il fallait lui donner.
        // L'ordre et les clés viennent de `piegesCroises()`, partagé avec la scène de table.
        foreach (self::piegesCroises($a) as $piege) {
            foreach ($this->lignesPiegeCroise($piege, $acteurNom) as $ligne) {
                $lignes[] = $ligne;
            }
        }

        // ACTIONS IMBRIQUÉES : l'action que l'embusqué joue tout de suite (`action`),
        // les embuscades d'un déplacement (`embuscades`) et les actions d'un monstre
        // qui en a joué plusieurs (`actions_composites`). `ligneType()` ne dit que
        // l'action elle-même — sans cet étalement, le bond du Dreadshifter était
        // annoncé et son coup ne l'était jamais.
        foreach ($this->actionsImbriquees($a) as $imbriquee) {
            foreach ($this->ligneAction($imbriquee, $acteurNom) as $ligne) {
                $lignes[] = $ligne;
            }
        }

        // SLY STORAGE (FL-Q p. 7, First Light) : une armoire dans la salle
        // fait tirer une SECONDE carte au premier fouilleur, résolue dans
        // l'ordre — `carte_armoire` la porte, de la MÊME forme qu'une action
        // `fouille_tresor` ordinaire (jusqu'à son propre piège imbriqué, si
        // elle en est un). Un effet automatique que rien n'annonce est
        // injouable : la ligne ci-dessous le dit avant de rendre la carte,
        // par un appel RÉCURSIF plutôt que de dupliquer la lecture d'une
        // carte de fouille.
        if (is_array($a['carte_armoire'] ?? null)) {
            $lignes[] = $this->info("Une armoire garnit la salle — {$acteurNom} tire une seconde carte");

            foreach ($this->ligneAction($a['carte_armoire'], $acteurNom) as $ligne) {
                $lignes[] = $ligne;
            }
        }

        // MONSTRE À PHASES (chantier 2026-10-04) : trois annonces AUTOMATIQUES
        // qu'aucun type d'action ne connaît — un héros, un allié, un sort ou un
        // reflet de sort peuvent tous amener une instance à 0 Body, et
        // `ligneType()` ne sait dire que « touché »/« vaincu ». Vérifiées ICI,
        // au-dessus de TOUS les types d'action, exactement comme les pièges
        // imbriqués plus haut — un effet automatique que rien n'annonce est
        // injouable (même règle, trois lignes plus bas dans ce fichier).
        // ⚠ Pas pour l'annonce AUTONOME du même nom (`type: changement_phase`, journalisée
        // à part par `MoteurDegats`) : `ligneType()` vient de la dire — la clé la redirait.
        if (is_array($a['changement_phase'] ?? null) && ($a['type'] ?? null) !== 'changement_phase') {
            foreach ($this->lignePhase($a['changement_phase']) as $ligne) {
                $lignes[] = $ligne;
            }
        }

        if (is_string($a['reaction_monstre'] ?? null)) {
            $lignes[] = $this->info(match ($a['reaction_monstre']) {
                'ignore_degats_attaque' => 'La créature ignore intégralement le coup — une défense à usage unique vient de jouer',
                'increvable_une_fois' => 'La créature s\'effondre… et tient debout à 1 PV, une seule fois',
                'jeton_ombre' => 'Le coup est absorbé par un jeton d\'ombre — la créature ne perd rien',
                'sacrifice_de_vrille' => 'La créature s\'effondre… sacrifie une de ses Vrilles et tient debout à 1 PV',
                // *Deflect* (Gruzbella, F9528 p. 25) : l'attaque part vers un autre héros — c'est ce héros que le coup nomme.
                'redirige_attaque' => 'La créature détourne l\'attaque sur un autre héros — une défense à usage unique vient de jouer',
                // *Reflection* (Magrian, F6646 p. 33) : le coup qui l'achèverait retombe sur un héros en vue.
                'reflexion' => 'Le coup est renvoyé sur un héros en vue — la créature ne perd rien',
                default => 'La créature active une défense à usage unique',
            });
        }

        if (is_array($a['reddition_monstre'] ?? null)) {
            $or = (int) ($a['reddition_monstre']['or'] ?? 0);
            $lignes[] = $this->info("Vaincue, la créature s'incline plutôt que de mourir — {$or} po rejoignent le trésor du groupe");
        }

        // Les DÉS du jet, attachés à la ligne qui décrit le coup (la première :
        // les suivantes sont des conséquences — chute, piège imbriqué). C'est
        // ce qui donne l'HISTORIQUE : le fil garde ses jets, là où l'overlay de
        // la manette ne montrait le sien que 3 secondes, et seulement pour SA
        // propre action — un joueur n'avait jamais vu un seul dé du monstre qui
        // le frappait.
        $des = $this->desDuJet($a, $acteurNom);

        if ($des !== null && $lignes !== []) {
            $lignes[0]['des'] = $des;
        }

        return $lignes;
    }

    /**
     * Les actions que ce payload porte EN LUI : sa propre ligne ne les dit pas.
     *
     * @param  array<string, mixed>  $a
     * @return list<array<string, mixed>>
     */
    private function actionsImbriquees(array $a): array
    {
        $liste = [];

        if (is_array($a['action'] ?? null) && isset($a['action']['type'])) {
            $liste[] = $a['action'];
        }

        foreach ((array) ($a['embuscades'] ?? []) as $embuscade) {
            if (is_array($embuscade)) {
                $liste[] = $embuscade;
            }
        }

        // DREAD SKULL : les figures qui paraissent à la vue d'un héros, chacune portant le tir
        // qu'elle joue aussitôt sous `action` (étalé par la première boucle de cette méthode).
        foreach ((array) ($a['apparitions'] ?? []) as $apparition) {
            if (is_array($apparition)) {
                $liste[] = $apparition;
            }
        }

        // ERRANT du surgissement (carte 2024 *Wandering Monster*) : la bête frappe aussitôt le
        // fouilleur — une attaque de monstre à part entière, dite sous la fouille qui l'a fait naître.
        if (is_array($a['frappe_errant'] ?? null)) {
            $liste[] = $a['frappe_errant'];
        }
        // Les figures SUIVANTES d'un errant multiple (lot E1), chacune au contact du fouilleur.
        foreach ((array) ($a['frappes_errants'] ?? []) as $frappe) {
            if (is_array($frappe)) {
                $liste[] = $frappe;
            }
        }

        if (($a['type'] ?? null) === 'actions_composites') {
            foreach ((array) ($a['actions'] ?? []) as $sous) {
                if (is_array($sous)) {
                    $liste[] = $sous;
                }
            }
        }

        return $liste;
    }

    /**
     * Le jet complet d'une action — les deux volées, et QUELLE FACE compte pour
     * chacune.
     *
     * Les faces seules ne sont pas affichables : un dé n'est un succès que
     * relativement à qui le lance (voir `ResultatAttaque::pourJournal()`). Le
     * moteur publie donc `face_touchante` / `face_defensive` avec chaque
     * payload, et cette méthode ne fait que les recopier en y joignant les deux
     * NOMS — sans eux, la manette affichait deux rangées de dés sans dire
     * laquelle appartenait à qui.
     *
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>|null null si aucun dé n'a été lancé
     */
    private function desDuJet(array $a, string $acteurNom): ?array
    {
        $atk = array_values((array) ($a['faces_attaque'] ?? []));
        $def = array_values((array) ($a['faces_defense'] ?? []));

        if ($atk === [] && $def === []) {
            // Pas d'attaque à deux camps ici : peut-être un jet UNILATÉRAL
            // (dé rouge, Mind, PIÈGE) publié directement sur cette action —
            // un sort à `resistance: des_rouges`/`jet_mind` ou un piège de sol
            // en action PRINCIPALE (`MoteurPieges`, `type: piege_declenche`)
            // porte ses dés au sommet du payload. `cible.nom` couvre les
            // sorts, `personnage.nom` couvre un piège (qui ne connaît pas de
            // `cible`) — sans ce repli, cet appel générique écraserait le nom
            // que `piegeDeclenche()` avait déjà résolu avec un `null`.
            $nomCible = $a['cible']['nom'] ?? $a['personnage']['nom'] ?? null;

            return $this->desJetUnilateral($a, $nomCible !== null ? (string) $nomCible : null);
        }

        // Qui frappe : le monstre a son propre nom, l'allié aussi ; sinon c'est
        // le héros qui agit. Qui encaisse : toujours `cible.nom`.
        $attaquant = match ($a['type'] ?? null) {
            'attaque_monstre', 'vol_draconique' => (string) ($a['monstre'] ?? 'Le monstre'),
            'attaque_allie' => (string) ($a['allie'] ?? 'Allié'),
            default => $acteurNom,
        };

        return $this->avecModificateurs([
            'atk' => $atk,
            'def' => $def,
            'touchante' => (string) ($a['face_touchante'] ?? 'crane'),
            'defensive' => (string) ($a['face_defensive'] ?? 'bouclier_blanc'),
            'attaquant' => $attaquant,
            'defenseur' => isset($a['cible']['nom']) ? (string) $a['cible']['nom'] : null,
            'touches' => isset($a['touches']) ? (int) $a['touches'] : null,
            'boucliers' => isset($a['boucliers']) ? (int) $a['boucliers'] : null,
        ], $a);
    }

    /**
     * Un jet UNILATÉRAL — une seule volée, PERSONNE en face : la cible d'un
     * sort à dés rouges (`des_resistance` — `ResolveurTour::sortDegats()` —
     * ou `des_rouges`, même mécanique publiée sous un autre nom par
     * `MoteurDread::degatsInfliges()`, la Boule de Flammes du MJ vue de
     * l'autre côté de la table, « one rule, both sides »), un jet de Mind
     * (`mind_cible` + `faces` — `ResolveurTour::sortMental()` côté héros,
     * `MoteurDread::sortDreadControle()` côté Dread, MÊME enum de faces que le
     * combat), ou le dé d'un piège de sol (`faces` + `touches`, sans
     * `mind_cible` — `MoteurPieges`). Les trois étaient CALCULÉS, PUBLIÉS, et
     * DESSINÉS NULLE PART (René, 2026-09-24 : « pour les sorts d'attaque avec
     * un lancer de dés pour résister, on ne voit pas le lancer de dé ») —
     * `JetDes` ne savait lire que l'attaque à deux camps.
     *
     * Point de passage UNIQUE, lu par `self` (le fil) ET {@see SceneDeTable}
     * (la table, via `app(JournalCombat::class)`) : deux détections de cette
     * même forme auraient dérivé au premier sort de résistance ajouté — la
     * même leçon que `Salles::indexDe()`.
     *
     * ⚠ La face gagnante est TOUJOURS celle du MOTEUR, jamais redéduite ici :
     * un dé rouge réussit sur 5 OU 6 (`DeRouge::facesGagnantes()`), un jet de
     * Mind ou de piège réussit sur un crâne (`App\Engine\Des\FaceDeCombat`).
     * On ne fait que RECOPIER cette décision dans la forme que `JetDes.vue`
     * sait déjà comparer.
     *
     * @param  array<string, mixed>  $a  le payload qui porte l'une des trois formes ci-dessus
     * @param  string|null  $nomCible  la cible/victime, si l'appelant la connaît déjà (piège : `personnage`, pas `cible`)
     * @return array<string, mixed>|null null si aucun dé n'a été lancé (cible immunisée à Mind 0, pas de résistance)
     */
    public function desJetUnilateral(array $a, ?string $nomCible = null): ?array
    {
        $nomCible ??= isset($a['cible']['nom']) ? (string) $a['cible']['nom'] : null;

        $desRouges = array_values((array) ($a['des_resistance'] ?? $a['des_rouges'] ?? []));

        if ($desRouges !== []) {
            // ⚠ Le verbe dit ce qui s'est PASSÉ, pas ce que la cible tentait :
            // « résiste » affiché à côté d'une Boule de Feu qui infligeait 1 PV
            // (verdict Morcar 2026-10-09 §2). Les dégâts QUI PASSENT décident —
            // rien ne passe : « résiste » ; une partie : « résiste en partie » ;
            // tout passe : « ne résiste pas ». `degats_annules` vient du même
            // jet (`reduireParDesRouges`), jamais redéduit des faces ici.
            $annules = (int) ($a['degats_annules'] ?? count(array_filter($desRouges, fn ($f) => DeRouge::reussit((int) $f))));
            $passes = isset($a['degats']) ? (int) $a['degats'] : null;

            return $this->avecModificateurs([
                'atk' => [],
                'def' => $desRouges,
                'touchante' => null,
                'defensive' => DeRouge::facesGagnantes(),
                'attaquant' => null,
                'defenseur' => $nomCible,
                'touches' => null,
                'boucliers' => isset($a['degats_annules']) ? (int) $a['degats_annules'] : null,
                'libelle_def' => match (true) {
                    $passes === null || $passes === 0 => 'résiste',
                    $annules > 0 => 'résiste en partie',
                    default => 'ne résiste pas',
                },
            ], $a);
        }

        // Jet de MIND : `mind_cible` est le marqueur — présent même quand
        // AUCUN dé n'a été lancé (Mind 0 = immunisé), c'est ce qui distingue
        // ce cas de « pas de jet de Mind du tout » plutôt que `faces` vide.
        if (array_key_exists('mind_cible', $a)) {
            $faces = array_values((array) ($a['faces'] ?? []));

            if ($faces === []) {
                return null; // immunisé : aucun dé, rien à dessiner
            }

            return $this->avecModificateurs([
                'atk' => [],
                'def' => $faces,
                'touchante' => null,
                'defensive' => 'crane',
                'attaquant' => null,
                'defenseur' => $nomCible,
                'touches' => null,
                'boucliers' => isset($a['succes']) ? (int) $a['succes'] : null,
                // Le jet de Mind a SA vérité (`issue`, décidée par `Engine\SortMental`) :
                // la cible a résisté, ou le sort a pris. Un sort qui prend ne « résiste » pas.
                'libelle_def' => ($a['issue'] ?? null) === 'subit_effet' ? 'ne résiste pas' : 'résiste',
            ], $a);
        }

        // UN DÉ À PALIERS (*Canaliser l'Effroi*, `paliers_d6`, `MoteurDread::degatsInfliges()`) : un d6, plus 1 par lanceur
        // adjacent, dont le TOTAL choisit les dégâts. Aucune face ne « réussit » — d'où `touchante: []` et la phrase de
        // fin de ligne décidée ici (`somme_atk`), à la place du compte de succès que `JetDes.vue` ferait sinon. Avant cette
        // branche, la table n'ouvrait aucune fenêtre pour ce sort et le fil ne montrait pas son dé (2026-11-06).
        if (array_key_exists('lanceurs_adjacents', $a) && isset($a['de'], $a['total'])) {
            $bonus = (int) $a['lanceurs_adjacents'];
            $degats = (int) ($a['degats'] ?? 0);

            return $this->avecModificateurs([
                'atk' => [(int) $a['de']],
                'def' => [],
                'touchante' => [],
                'defensive' => null,
                'attaquant' => null,
                'defenseur' => $nomCible,
                'touches' => null,
                'boucliers' => null,
                'libelle_atk' => 'lance le dé',
                'somme_atk' => 'total '.(int) $a['total'].' → '.($degats > 0 ? "{$degats} PV" : 'aucun dégât'),
            ], ($mods = array_values(array_filter([
                $bonus > 0 ? ['source' => $bonus > 1 ? 'lanceurs adjacents' : 'lanceur adjacent', 'valeur' => $bonus, 'sur' => 'attaque'] : null,
                // AMAS DE CRISTAL (mode classique, lot E2 — Delthrak p. 3) : le lanceur touche un cristal debout.
                (int) ($a['cristal'] ?? 0) > 0 ? ['source' => 'amas de cristal', 'valeur' => (int) $a['cristal'], 'sur' => 'attaque'] : null,
            ]))) !== [] ? $a + ['modificateurs' => $mods] : $a);
        }

        // SAUT par-dessus des SABLES MOUVANTS : UN dé de combat dont la face qui fait
        // réussir est celle du catalogue (`face_requise`, ici le bouclier noir) — le
        // marqueur de cette forme. Ni `mind_cible`, ni `touches`.
        if (array_key_exists('face_requise', $a) && array_key_exists('faces', $a)) {
            $faces = array_values((array) $a['faces']);

            if ($faces === []) {
                return null;
            }

            return $this->avecModificateurs([
                'atk' => [],
                'def' => $faces,
                'touchante' => null,
                'defensive' => (string) $a['face_requise'],
                'attaquant' => null,
                'defenseur' => $nomCible,
                'touches' => null,
                'boucliers' => count(array_filter($faces, fn ($f) => $f === $a['face_requise'])),
                'libelle_def' => ! empty($a['franchi']) ? 'saute' : 'retombe',
            ], $a);
        }

        // PIÈGE de sol : lui seul lance, sans défense en face — `faces` SANS
        // `mind_cible` le distingue du cas précédent (les deux publient une
        // clé `faces`, jamais ensemble).
        if (array_key_exists('faces', $a) && array_key_exists('touches', $a)) {
            $faces = array_values((array) $a['faces']);

            if ($faces === []) {
                return null;
            }

            return $this->avecModificateurs([
                'atk' => $faces,
                'def' => [],
                'touchante' => 'crane',
                'defensive' => null,
                'attaquant' => isset($a['piege']['nom']) ? (string) $a['piege']['nom'] : null,
                'defenseur' => $nomCible,
                'touches' => (int) $a['touches'],
                'boucliers' => null,
            ], $a);
        }

        // Un JET DE COMPÉTENCE de Mind (`ResolveurTour::resoudreJet()`) :
        // `attribut`/`issue`/`faces`, sans `mind_cible` (qui ne marque QUE les
        // sorts qui touchent une victime) ni `touches` (qui ne marque QUE les
        // pièges de sol). Sans cette branche, `avantage_jet_mind` (« +1 dé de
        // Mind ciblé ») modifiait un jet que le fil ne dessinait jamais — un
        // modificateur publié et rendu nulle part est le même défaut qu'un
        // payload muet. Le Body n'a pas ce talent : la garde reste sans risque.
        if (($a['attribut'] ?? null) === 'mind' && array_key_exists('faces', $a) && array_key_exists('issue', $a)) {
            $faces = array_values((array) $a['faces']);

            if ($faces === []) {
                return null;
            }

            return $this->avecModificateurs([
                'atk' => [],
                'def' => $faces,
                'touchante' => null,
                'defensive' => 'crane',
                'attaquant' => null,
                'defenseur' => $nomCible,
                'touches' => null,
                // Le COMPTE des faces gagnantes (les crânes du jet de Mind), pas un drapeau
                // 0/1 : le bloc `des` publiait `boucliers: 1` sur un jet sans un seul
                // bouclier (verdict Jungle 2026-10-10 §3). La clé garde son nom historique ;
                // `defensive` ('crane') dit de quelle face il s'agit.
                'boucliers' => count(array_filter($faces, fn ($f) => $f === 'crane')),
                'libelle_def' => 'tente',
            ], $a);
        }

        return null;
    }

    /**
     * Colle `modificateurs` (groupe 3, `docs/contrat-api.md` §« Un talent qui
     * s'active tout seul se VOIT ») sur un jet déjà mis en forme, QUAND le
     * payload moteur en porte. Point de passage unique : les DEUX formes de jet
     * (`desDuJet()` à deux camps, `desJetUnilateral()` à une volée) le
     * traversent, jamais une recopie locale.
     *
     * @param  array<string, mixed>  $des
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    private function avecModificateurs(array $des, array $a): array
    {
        if (isset($a['modificateurs']) && is_array($a['modificateurs']) && $a['modificateurs'] !== []) {
            $des['modificateurs'] = $a['modificateurs'];
        }

        return $des;
    }

    /**
     * Une réaction hors tour ACCEPTÉE : ce qu'elle a fait, et — pour un
     * artefact à plancher — ce que son dé de perte a décidé.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function reaction(array $a): array
    {
        if (empty($a['active'])) {
            return [];
        }

        $nom = (string) ($a['sort'] ?? 'Une réaction');
        $issue = $this->issueReaction($a);

        return [[
            'texte' => $issue !== null ? "{$nom} : {$issue}" : ($a['personnage'] ?? 'Un héros')." — {$nom}",
            'ton' => ! empty($a['artefact_perdu']) ? 'degats' : 'info',
        ]];
    }

    /**
     * CE QUE la réaction a changé, sans son nom — `null` si rien de chiffré.
     *
     * ⚠ Public : la scène de table (`SceneDeTable::depuisReaction()`) le reprend
     * tel quel. Deux formulations d'une même parade auraient dérivé.
     *
     * @param  array<string, mixed>  $a
     */
    public function issueReaction(array $a): ?string
    {
        $victime = (string) ($a['victime'] ?? 'le héros');
        $annules = (int) ($a['degats_annules'] ?? 0);

        $issue = match (true) {
            // VISION DU FUTUR (2026-10-08) : la phrase est DÉCIDÉE par le serveur
            // (`MoteurReactions`), elle dit ce que la relance a donné.
            ($a['action'] ?? null) === ReactionEffet::RELANCE_JET && ($a['texte'] ?? '') !== '' => (string) $a['texte'],
            ($a['action'] ?? null) === ReactionEffet::PLANCHER_PV => "{$victime} reste à 1 PV",
            $annules > 0 => "{$annules} dégât".($annules > 1 ? 's' : '').' annulé'.($annules > 1 ? 's' : '')." pour {$victime}",
            default => null,
        };

        // Le dé de perte des Cendres du Phénix : « on a 5 or 6, this artifact
        // is lost ». René (2026-09-16) : « il faut s'assurer de valider après
        // utilisation si la carte reste ou est détruite » — on le dit.
        if ($issue !== null && isset($a['de_artefact'])) {
            $issue .= ' — dé '.(int) $a['de_artefact'].' : '.(! empty($a['artefact_perdu'])
                ? 'l\'artefact se consume'
                : 'l\'artefact est conservé');
        }

        return $issue;
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function ligneType(array $a, string $acteurNom): array
    {
        return match ($a['type'] ?? null) {
            'attaque' => $this->attaqueHeros($a, $acteurNom),
            // Techniques du Moine : le fil doit dire ce que le style vient de
            // faire, sinon un Feu dépensé ressemblerait à un tour perdu.
            'style' => [$this->info(($a['technique'] ?? 'Une technique').' — '.$acteurNom.' prend sa garde')],
            'rayon' => $this->rayon($a, $acteurNom),
            'sort_dread_porteur' => $this->sortDreadPorteur($a, $acteurNom),
            'degat_differe' => [[
                'texte' => "{$acteurNom} embrase ".($a['cible']['nom'] ?? 'la cible')." (−{$a['degats']} PV) — la braise achèvera son œuvre",
                'ton' => 'degats',
            ]],
            'braise' => [[
                'texte' => ($a['monstre'] ?? 'La créature').' est consumée par la braise (−'.($a['degats'] ?? 0).' PV)'
                    .(! empty($a['vaincu']) ? ' — elle tombe !' : ''),
                'ton' => ! empty($a['vaincu']) ? 'mort' : 'degats',
            ]],
            // FAVEUR « Hold the Line » (Hopekins Rest) : un monstre qui s'éloigne
            // des 8 cases du porteur, et le dé de combat qui décide. Rien n'était
            // rendu jusqu'ici : `ligneType()` ignorait ce type → un effet
            // automatique muet, pire qu'un effet sans payload.
            'faveur_hold_the_line' => [[
                'texte' => ($a['personnage'] ?? 'Un héros')." (Hold the Line) — ".($a['monstre'] ?? 'la créature')." s'éloigne : "
                    .(! empty($a['touche'])
                        ? 'un crâne, −1 PV'.(! empty($a['vaincu']) ? ' — il tombe !' : '')
                        : 'aucun crâne'),
                'ton' => empty($a['touche']) ? 'info' : (empty($a['vaincu']) ? 'degats' : 'mort'),
            ]],
            // FAVEUR « Peacekeeper » : le monstre est COMPTÉ pour la quête, l'or ne
            // se verse qu'à la fin d'une quête GAGNÉE (« at the end of that quest ») —
            // la ligne le dit, sans rien encaisser ici.
            'faveur_peacekeeper' => [$this->info(
                ($a['personnage'] ?? 'Un héros')." (Peacekeeper) — ".($a['monstre'] ?? 'la créature')." est vaincu : "
                    .(int) ($a['vaincus_quete'] ?? 0).' vaincu(s) cette quête, '
                    .(int) ($a['or_en_attente'] ?? 0).' po à la fin si elle est gagnée',
            )],
            // Frappe balayée : la ligne ANNONCE la salve, les frappes qui
            // suivent la détaillent cible par cible.
            'attaque_balayee' => [$this->info(
                "{$acteurNom} — ".($a['capacite'] ?? 'frappe balayée')." : {$a['cibles']} ennemi".
                (((int) ($a['cibles'] ?? 0)) > 1 ? 's' : '').' au contact',
            )],
            // HURLEMENT / MOT DE POUVOIR (lot A) : la ligne NOMME ceux qui perdent leur tour — « Hurlement : Gobelin,
            // Orc perdent leur prochain tour ». Le tour des monstres dira ensuite « passe son tour » (`monstre_saute_tour`).
            'saute_tour_monstre' => [$this->info(
                "{$acteurNom} — ".($a['capacite'] ?? 'Hurlement').' : '
                .implode(', ', array_map(
                    static fn (array $cible): string => (string) ($cible['nom'] ?? 'un monstre'),
                    array_values(array_filter((array) ($a['cibles'] ?? []), 'is_array')),
                ))
                .(count((array) ($a['cibles'] ?? [])) > 1 ? ' perdent' : ' perd').' leur prochain tour',
            )],
            // FLÈCHE TRAVERSANTE (lot A) : la ligne dit DANS QUELLE direction le tir part et combien de cibles la ligne
            // porte ; chaque frappe se détaille ensuite par ses propres lignes de jet.
            'tir_traversant' => [$this->info(
                "{$acteurNom} — ".($a['capacite'] ?? 'Flèche traversante').' : tir '
                .(Rayon::DIRECTIONS[(string) ($a['direction'] ?? '')][2] ?? '')
                .', '.(int) ($a['cibles'] ?? 0).' ennemi'.((int) ($a['cibles'] ?? 0) > 1 ? 's' : '').' sur la ligne',
            )],
            'sort', 'parchemin' => $this->sort($a, $acteurNom),
            // Un jet de héros en attente de sa Vision du futur : l'action n'a pas
            // encore eu lieu, le fil le dit pour qu'on ne croie pas à un silence.
            'jet_en_attente' => [$this->info(($a['personnage'] ?? 'Un héros').' a lancé les dés — '.($a['sort'] ?? 'Vision du futur').' lui est proposée')],
            // VOILE D'OMBRE (2026-10-08) : le jeton retiré au début du tour du
            // lanceur, et la dissipation — un effet automatique que rien
            // n'annonce est injouable. Le texte est décidé par `MoteurOmbre`.
            'ombre_decompte' => [$this->info((string) ($a['texte'] ?? 'Le voile d\'ombre s\'amincit.'))],
            // Fardeau du porteur (Talisman du Savoir maudit, 2026-10-29) : le texte est décidé par `MoteurFardeau` (jet,
            // seuil, perte), comme le voile d'ombre décide le sien. Le fil le lit tel quel.
            'fardeau_porteur' => [$this->info((string) ($a['texte'] ?? 'Le fardeau du porteur pèse sur lui.'))],
            // Un monstre sous le voile qui ne frappe pas : sans cette ligne il
            // resterait les bras ballants sans qu'on sache pourquoi.
            'monstre_dans_l_ombre' => [$this->info(($a['monstre'] ?? 'Un monstre')." est sous un voile d'ombre — il ne peut pas attaquer")],
            // Le déplacement reste MUET par principe (le fil raconterait
            // chaque pas). L'avertissement de *Sens du piège* qui vivait ici
            // (« X pressent 2 pièges tout près ») est CONVERGÉ vers le popup
            // `talents_declenches` depuis le 2026-09-25 : la même information,
            // annoncée deux fois, nommait le talent nulle part.
            // ⚠ Seuls les jets de TERRAIN se disent (Brasier, Rivière gelée) :
            // un dé lancé en marchant est un effet automatique.
            'deplacement' => [...$this->jetsDeTerrain($a, $acteurNom), ...$this->piegesPressentis($a, $acteurNom), ...$this->pauseRevelation($a, $acteurNom)],
            'terrain_monstre' => $this->terrainMonstre($a),
            // MARE (Jungles of Delthrak p. 4) : la fouille de trésor qui rend 1 PV
            // au lieu d'une carte — sans cette ligne, le soin serait muet.
            'boire_mare' => [[
                'texte' => "{$acteurNom} boit à la mare : +".(int) ($a['soin'] ?? 0).' PV de Body',
                'ton' => 'succes',
            ]],
            // CHEMINÉE (First Light, FL-Q p. 7) : le même soin qu'à la Mare, rendu
            // par le foyer — sans cette ligne, le choix de ne pas piocher serait muet.
            'soin_cheminee' => [[
                'texte' => "{$acteurNom} se réchauffe à la cheminée : +".(int) ($a['soin'] ?? 0).' PV de Body, sans carte de trésor',
                'ton' => 'succes',
            ]],
            // COCON (Jungles of Delthrak p. 4) : une action, aucun jet, l'obstacle
            // disparaît du plateau.
            'detruire_par_action' => [$this->info("{$acteurNom} détruit : ".($a['mobilier'] ?? 'un obstacle'))],
            // SALLE DANGEREUSE : la chaleur d'une forge ou d'une fournaise qui brûle le héros dans sa salle, et son désamorçage.
            'salle_dangereuse' => $this->salleDangereuse($a),
            'desamorcage_mobilier' => $this->desamorcageMobilier($a, $acteurNom),
            'piege_esquive' => $this->piegeEsquive($a, $acteurNom),
            'jet' => $this->jet($a, $acteurNom),
            'desamorcage' => $this->desamorcage($a, $acteurNom),
            // Le saut PAR LE BOUT d'une fosse longue (`saut: long`, F7539 p. 6) se dit à part : il ne se saute pas, il se traverse.
            'franchissement' => ($a['saut'] ?? null) === 'long'
                ? $this->issueSimple($a, $acteurNom, 'franchit la fosse longue par le bout', 'tombe dans la fosse longue')
                : $this->issueSimple($a, $acteurNom, 'franchit la fosse', 'chute dans la fosse'),
            'relever' => [$this->info(($a['libelle'] ?? "{$acteurNom} relève un compagnon"))],
            // RELÈVEMENT STORY (Jungles of Delthrak, F9907 p. 5) : un héros à terre regagne
            // 1 point de Corps et se relève à l'ouverture du round. Sans cette ligne, le
            // fil ne dirait pas pourquoi un héros qu'on croyait à terre rejoue.
            'regain_corps' => [[
                'texte' => ($a['nom'] ?? 'Un héros').' regagne un point de Corps et se relève',
                'ton' => 'succes',
            ]],
            // ⚠ ÉQUIPER/RANGER ÉTAIENT MUETS (ils tombaient sur `default`) :
            // le fil se taisait sur un geste qui coûte pourtant l'action du
            // tour en pleine quête. Corrigé EN MÊME TEMPS que l'ajout
            // d'échanger/jeter, même règle — un effet que rien n'annonce est
            // injouable.
            'equiper' => [$this->info("{$acteurNom} équipe ".($a['objet'] ?? 'un objet'))],
            'desequiper' => [$this->info("{$acteurNom} range ".($a['objet'] ?? 'un objet'))],
            // ⚠ `usage_objet` TOMBAIT SUR `default` (eau bénite,
            // chausse-trappes, bombe fumigène, et désormais le Cor des
            // Hearthkin) : un effet automatique que rien n'annonce est
            // injouable, la même faute qu'équiper/ranger ci-dessus, trouvée
            // en câblant le Cor (lot First Light C, 2026-09-30).
            'usage_objet' => $this->usageObjet($a, $acteurNom),
            // ÉCHANGER / JETER (doc 01 §7, 2026-09-17) : jeter est le seul
            // geste du jeu qui détruit de la valeur sans rien rendre — le fil
            // doit le dire aussi clairement que la confirmation le demande
            // côté manette.
            // ⚠ CETTE LIGNE A MENTI À CHAQUE ÉCHANGE (trouvé en jouant à deux
            // le 2026-09-18, jamais par un test). Elle lisait `objet`/`vers`,
            // la forme du DON unidirectionnel de la première livraison ; depuis
            // que l'échange est une SÉANCE, le payload porte `avec`, `donne` et
            // `recu`. Les deux `??` tiraient donc systématiquement et le fil
            // annonçait « donne un objet à un allié » quoi qu'il se passe — un
            // effet annoncé sans être dit, ce qui coûte autant qu'un effet muet.
            // ⚠ La dérive est invisible au diff : le formateur et le résolveur
            // vivent dans deux fichiers, et un repli `??` transforme un champ
            // renommé en phrase plausible plutôt qu'en erreur.
            'echanger' => [$this->info($this->echange($a, $acteurNom))],
            'jeter' => [$this->info("{$acteurNom} jette ".($a['objet'] ?? 'un objet').' — définitif')],
            'attaque_allie' => $this->attaqueOffensive($a['allie'] ?? 'Allié', $a),
            'attaque_monstre' => $this->enTeteDefi($a, $this->attaqueMonstre($a)),
            // MOBILIER ATTAQUABLE (PV + défense, 2026-10-04) : Crystal
            // Cluster, Haut Autel, Coffre du Dread — un effet automatique
            // (les PV qui tombent) que rien n'annonçait serait injouable,
            // exactement la faute que ce fichier corrige partout ailleurs.
            'attaque_mobilier' => $this->attaqueMobilier($a, $acteurNom),
            'danger_chute', 'danger_roule', 'danger_avance', 'danger_detruit', 'danger_sans_effet' => $this->dangerMobile($a),
            'fouille_tresor', 'fouille_mobilier' => $this->fouille($a, $acteurNom),
            'actionner_levier' => $this->levier($a, $acteurNom),
            // PORTE DE PIERRE (Against the Ogre Horde p. 4) : un effet
            // automatique (le jet de crânes) que rien n'annonçait serait
            // injouable — surtout l'ÉCHEC, qui ne laisse AUCUNE trace sur la
            // carte (la porte reste fermée, identique à avant le jet).
            'forcer_porte_pierre' => [[
                'texte' => ! empty($a['reussi'])
                    ? "{$acteurNom} force la porte de pierre — {$a['cranes']} crâne(s), elle s'ouvre !"
                    : "{$acteurNom} pousse la porte de pierre — {$a['cranes']} crâne(s), elle ne cède pas",
                'ton' => ! empty($a['reussi']) ? 'succes' : 'echec',
            ]],
            // PORTE À CONDITION (Kellar's Keep, 2026-10-23) : le jet dit son total et la condition, et un échec dit qu'il clôt le tour.
            'forcer_porte_condition' => $this->porteCondition($a, $acteurNom),
            'forcer_grille' => $this->porteCondition($a, $acteurNom),
            // MÉTAMORPHE : le tirage à la mort (la carte tirée, ou la mort pour de bon).
            'metamorphe_tirage' => $this->metamorpheTirage($a),
            'piege_declenche' => $this->piegeDeclenche($a, $acteurNom),
            'descente_fosse' => [
                $this->info("{$acteurNom} descend volontairement dans ".mb_strtolower((string) ($a['piege']['nom'] ?? 'la fosse'))),
                ...(is_array($a['declenchement'] ?? null) ? $this->piegeDeclenche($a['declenchement'], $acteurNom) : []),
            ],
            // PIÈGES MAGIQUES (Wizards of Morcar, lot 1b) : cinq événements,
            // chacun annoncé — jeton posé, explosion, téléportation, ouragan,
            // désamorçage. Voir `piegeMagique()`.
            'piege_amorce', 'piege_explosion', 'piege_teleporte', 'piege_bourrasque',
            'piege_desarme_embrasement' => $this->piegeMagique($a, $acteurNom),
            // Neutre (lot A, 2026-10-23) : la même condition `saute_tour` vient de Tempête, de Hurlement ou de Mot de
            // pouvoir, et le tour sauté ne garde pas sa source. Dire « pris dans la tempête » mentirait pour les deux autres.
            'monstre_saute_tour' => [$this->info(($a['monstre'] ?? 'Le monstre').' passe son tour')],
            'monstre_paralyse' => [$this->info(($a['monstre'] ?? 'Le monstre').' est paralysé par la flamme — il ne peut ni bouger, ni frapper, ni parer')],
            'monstre_endormi' => [$this->info(($a['monstre'] ?? 'Le monstre').' dort')],
            'heros_endormi' => [$this->info(($a['personnage'] ?? $acteurNom).' est endormi — tour sauté')],
            // ⚠ LA MAGIE DU MJ ÉTAIT MUETTE. `sort_dread` n'avait aucun cas
            // ici et tombait au `default` : le boss lançait, un héros perdait
            // ses PV, et le fil du combat n'en disait pas un mot. C'est le même
            // défaut que le piège marché de 2026-08-05, et la même règle qu'il
            // enfreint — un effet automatique que rien n'annonce est injouable.
            'sort_dread' => $this->sortDread($a, $acteurNom),
            // EMBUSCADE (Dreadshifter) : le coffre se révèle. Un effet
            // automatique que rien n'annonce est injouable.
            // Mode classique (lot E2, Morcar p. 4) : la fausse porte, et les quatre déclencheurs (`cause`).
            'embuscade' => [[
                'texte' => ($a['monstre'] ?? 'Une créature').' jaillit '.(($a['etait'] ?? 'coffre') === 'porte' ? 'de la porte' : 'du coffre')
                    .' — c\'était une embuscade'
                    .match ($a['cause'] ?? 'approche') {
                        'fouille' => isset($a['declencheur']['nom']) ? ' ('.$a['declencheur']['nom'].' fouillait les lieux)' : '',
                        'tresor' => isset($a['declencheur']['nom']) ? ' et attaque '.$a['declencheur']['nom'].', qui cherchait le trésor' : '',
                        'tour_du_mj' => ' (au tour de Zargon)',
                        default => isset($a['declencheur']['nom']) ? ' ('.$a['declencheur']['nom'].' s\'est approché·e)' : '',
                    },
                'ton' => 'degats',
            ]],
            // EFFETS AUTOMATIQUES DES SORCIERS DE MORCAR (jeton d'ombre absorbé,
            // marteau brisé, coup de corne, buff de faction…) : le texte est
            // composé par le moteur qui a décidé, jamais re-dérivé ici.
            'effet_dread' => [[
                'texte' => (string) ($a['texte'] ?? 'Un effet du Dread se produit'),
                'ton' => (string) ($a['ton'] ?? 'info'),
            ]],
            // EFFET GLOBAL DE QUÊTE (Gruulob, « All Goblins in this quest… ») : la phrase
            // DÉCIDÉE par `EffetsGlobauxQuete::texte()`, rendue telle quelle.
            'effet_global_quete' => [[
                'texte' => (string) ($a['texte'] ?? 'Un effet global est en jeu'),
                'ton' => (string) ($a['ton'] ?? 'info'),
            ]],
            // POSSESSION (*Possess*, High Mage) : le MJ déplace le héros à sa place.
            'possession_deplacement' => [[
                // Déjà au contact : la possession ne marche pas, elle le dit (`HerosJoueParLeMj::auContact()`).
                'texte' => ($a['personnage'] ?? 'Un héros').' est possédé : '
                    .(($a['de'] ?? null) === ($a['vers'] ?? null)
                        ? 'il reste au contact'.(! empty($a['vers_monstre']) ? ' de '.$a['vers_monstre'] : '')
                        : 'il avance de force'.(! empty($a['vers_monstre']) ? ' vers '.$a['vers_monstre'] : ''))
                    .' — sans attaquer',
                'ton' => 'subit',
            ]],
            // AGAINST THE OGRE HORDE (F9528 p. 10-11) — voir `LignesSorciersDuDread`.
            'verrou_mental_tour' => $this->verrouMentalTour($a),
            'verrou_mental_leve' => $this->verrouMentalLeve($a),
            'domination_deplacement' => $this->dominationDeplacement($a),
            'domination_attaque' => $this->dominationAttaque($a),
            'domination_sort' => $this->dominationSort($a),
            // MALÉDICTION DU LOUP-GAROU (F7539 p. 10-11) — voir `LignesMaledictionLoup`.
            'malediction_jet' => $this->maledictionJet($a),
            'loup_deplacement' => $this->loupDeplacement($a),
            'loup_attaque' => $this->loupAttaque($a),
            'loup_reprend_forme' => $this->loupReprendForme($a),
            // GRÉSIL AVEUGLANT qui retombe, en tête de la phase des monstres.
            'conditions_levees' => array_map(
                fn (array $l) => $this->info(($l['nom'] ?? 'Un héros').' : '.($l['condition'] ?? 'l\'effet').' se dissipe'),
                (array) ($a['levees'] ?? []),
            ),
            'sort_dread_annule' => [$this->info("{$acteurNom} amorce ".($a['sort'] ?? 'un sort').' — sans effet')],
            'rupture_sort_dread' => $this->ruptureSortDread($a),
            'tour_perdu' => [$this->info(($a['nom'] ?? 'Le héros').' est encore étourdi — il passe son tour')],
            // Le rejeu qui suit le tour perdu : sans cette ligne, les monstres jouaient deux fois de suite sans qu'aucune
            // phrase ne dise pourquoi.
            'phase_rejouee' => [$this->info('Aucun héros ne peut agir : Zargon joue encore')],
            // ⚠ Un objet à charges se BRISE au dernier usage (René, 2026-09-16) :
            // sans cette ligne, l'arc disparaissait de la main de l'elfe sans
            // un mot — et redevenait trouvable dans les coffres sans que
            // personne sache qu'il était parti.
            'objet_detruit' => [$this->info(($a['objet'] ?? 'Un artefact').' de '.($a['personnage'] ?? 'un héros').' est épuisé et se brise')],
            // ⚠ LES RÉACTIONS ÉTAIENT MUETTES : elles retombaient sur `default`.
            // Les Cendres du Phénix sauvaient un héros, lançaient leur dé de
            // perte, et le fil n'en disait rien — ni le sauvetage, ni si
            // l'artefact restait ou se consumait.
            'reaction' => $this->reaction($a),
            'liberer_entraves' => [$this->info(
                ! empty($a['lianes_detruites'])
                    ? (! empty($a['sur_soi'])
                        ? "{$acteurNom} arrache les lianes qui le retenaient — le piège disparaît"
                        : "{$acteurNom} détruit les lianes qui retenaient ".($a['cible']['nom'] ?? 'son compagnon')." — le piège disparaît")
                    : (! empty($a['sur_soi'])
                        ? "{$acteurNom} s'arrache aux ronces"
                        : "{$acteurNom} taille les ronces qui retiennent ".($a['cible']['nom'] ?? 'son compagnon')),
            )],
            // Mur de Glace qui fond, ou qui vole en éclats — plan glace phase
            // 2 : sans cette ligne, une case bloquant un couloir disparaîtrait
            // du plateau sans qu'aucune manette ne le dise, et un joueur
            // verrait un passage s'ouvrir de lui-même.
            'glace_dissipee' => [$this->glaceDissipee($a)],
            // Draconic Flight (First Light, carte Dragon) : le déplacement
            // traverse la mêlée avant de frapper — sans cette ligne, le
            // Dragon se téléporterait au contact aux yeux du joueur, et le
            // franchissement (la moitié de la carte qui EST portée) resterait
            // un calcul muet, exactement le défaut que la Boule de Flammes du
            // MJ a cessé d'être.
            'vol_draconique' => $this->volDraconique($a),
            // ---- Les effets AUTOMATIQUES qui n'avaient aucune phrase (verdict Morcar
            // 2026-10-09 §1) : `default => []` les rendait muets sans que rien ne
            // l'écrive. Les phrases vivent dans `LignesEffetsAutomatiques`.
            'condition_terminee' => $this->conditionTerminee($a),
            // Potion d'héroïsme bue sans frappe (2026-10-17) : la phrase est décidée par le moteur.
            'breuvage_dissipe' => $this->breuvageDissipe($a),
            'attaque_supplementaire_perdue' => $this->attaqueSupplementairePerdue($a),
            'saignement' => $this->saignement($a),
            'sort_regagne' => $this->sortRegagne($a),
            'changement_phase' => $this->changementPhaseJournalise($a),
            'reaction_monstre' => $this->reactionMonstreJournalisee($a),
            'monstres_reveles' => $this->monstresReveles($a),
            'vote_resolu' => $this->voteResolu($a),
            'recompense_quete' => $this->recompenseQuete($a),
            'note_de_quete' => $this->noteDeQuete($a),
            'crane_pose' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' est au seuil de la mort : sans soin avant son prochain tour, c\'est la mort',
                'ton' => 'chute',
            ]],
            'heros_mort' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' est mort'.match ($a['affaires'] ?? null) {
                    'au_sol' => ' — ses affaires restent au sol',
                    'volees' => ' — seul, ses affaires sont aussitôt emportées par un monstre',
                    default => '',
                },
                'ton' => 'mort',
            ]],
            // LA CHARGE (lot K5k) : prise, ou lâchée par un porteur à terre.
            'charge_prise' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' prend '.($a['charge'] ?? 'la charge').' — un seul dé de déplacement pour qui la porte',
                'ton' => 'info',
            ]],
            'charge_lachee' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' tombe et lâche '.($a['charge'] ?? 'la charge').' : elle reste sur sa case',
                'ton' => 'subit',
            ]],
            'reputation' => [[
                'texte' => ((int) ($a['variation'] ?? 0) > 0 ? 'Le groupe gagne ' : 'Le groupe dépense ').abs((int) ($a['variation'] ?? 0))
                    .' jeton(s) de réputation (total : '.(int) ($a['total'] ?? 0).')',
                'ton' => (int) ($a['variation'] ?? 0) > 0 ? 'succes' : 'info',
            ]],
            'barde_remplacant' => [[
                'texte' => 'Un barde paraît auprès de '.($a['mort'] ?? 'du héros tombé').' : le joueur le prend en main'
                    .((int) ($a['objets'] ?? 0) > 0 ? ' et ramasse ses affaires' : '').' — il agira au prochain tour',
                'ton' => 'succes',
            ]],
            'insubstantiel' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' devient insubstantiel : '.(($a['usage'] ?? null) === 'murs'
                    ? 'il traversera les murs à ce déplacement'
                    : 'deux dés de plus ('.implode(' + ', array_map('intval', (array) ($a['des'] ?? []))).'), '.(int) ($a['deplacement'] ?? 0).' cases ce tour')
                    .' — '.(int) ($a['restants'] ?? 0).' usage(s) restant(s)',
                'ton' => 'info',
            ]],
            'recherche_captif' => [[
                'texte' => ! empty($a['trouve'])
                    ? ($a['nom'] ?? $acteurNom).' trouve '.($a['captif'] ?? 'le captif').' parmi les monstres ; l\'allié se fait connaître et rejoint les héros'
                    : ($a['nom'] ?? $acteurNom).' cherche '.($a['captif'] ?? 'le captif').' : personne de ce nom dans cette salle',
                'ton' => ! empty($a['trouve']) ? 'succes' : 'info',
            ]],
            'apnee' => [[
                'texte' => ! empty($a['noye'])
                    ? ($a['nom'] ?? $acteurNom).' n\'a plus d\'air : il se noie'
                    : ($a['nom'] ?? $acteurNom).' retient son souffle — tour '.(int) ($a['tour'] ?? 1).' sur '.(int) ($a['max'] ?? 7),
                'ton' => ! empty($a['noye']) ? 'degats' : 'subit',
            ]],
            'rappel_figure' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' rappelle à '.($a['figure'] ?? 'la figure').' son passé ('.str_replace('_', ' ', (string) ($a['face'] ?? 'crane')).') : '
                    .(! empty($a['apaisee']) ? 'elle brise l\'enchantement de Zargon, remercie les héros et s\'efface, apaisée'
                        : (! empty($a['touche']) ? 'elle perd 1 point d\'Esprit ('.(int) ($a['mind_restant'] ?? 0).' restant(s))' : 'elle reste sourde')),
                'ton' => ! empty($a['touche']) ? 'succes' : 'info',
            ]],
            'geste_de_quete' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' — '.($a['libelle'] ?? 'un geste'),
                'ton' => 'info',
            ]],
            'offre_prise' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' accepte : '.($a['libelle'] ?? 'l\'offre'),
                'ton' => 'info',
            ]],
            'mercenaire_retenu' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' garde '.($a['mercenaire'] ?? 'son mercenaire').' pour cette quête ('.(int) ($a['or'] ?? 0).' po)',
                'ton' => 'info',
            ]],
            'mercenaire_congedie' => [[
                'texte' => ($a['mercenaire'] ?? 'Un mercenaire').' quitte le service'.(isset($a['nom']) ? ' de '.$a['nom'] : '').' : il n\'est pas engagé pour cette quête',
                'ton' => 'info',
            ]],
            'deguisement_perdu' => [[
                'texte' => ($a['nom'] ?? $acteurNom).match ($a['raison'] ?? '') {
                    'arme' => ' frappe avec une arme trop voyante : son déguisement tombe',
                    'sort' => ' lance un sort : son déguisement tombe',
                    'armure' => ' revêt une armure trop voyante : son déguisement tombe',
                    default => ' retire son déguisement',
                },
                'ton' => 'subit',
            ]],
            // GLYPHES (lot K6).
            'glyphe_decouvert' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' découvre un glyphe magique gravé ici',
                'ton' => 'info',
            ]],
            'glyphe_detruit' => [[
                'texte' => ($a['nom'] ?? $acteurNom).(($a['par'] ?? '') === 'cheminee'
                    ? ' jette le glyphe au feu : il brûle, le piège est désarmé'
                    : ' détruit le glyphe avec le parchemin-clé, qui disparaît'),
                'ton' => 'succes',
            ]],
            // QUÊTE DOUBLE (lot K5p) : le héros quitte le plateau ; le dernier fait basculer la partie.
            'passage_double' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' emprunte le passage vers '.($a['vers'] ?? 'l\'autre moitié de la quête')
                    .((int) ($a['restants'] ?? 0) === 0
                        ? ' — tout le groupe y est passé'
                        : ' — il attend les autres ('.(int) $a['restants'].' encore dans cette partie du donjon)'),
                'ton' => 'info',
            ]],
            // ÉQUIPEMENT CONFISQUÉ (lot K5j) : au départ, le héros laisse tout à la consigne.
            'confiscation' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' doit tout laisser : '.self::affairesConsignees((int) ($a['objets'] ?? 0), (int) ($a['or'] ?? 0))
                    .' — tout attend quelque part dans le donjon',
                'ton' => 'subit',
            ]],
            'depouille_ramassee' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' ramasse les affaires de '.($a['mort'] ?? '?')
                    .(($a['objets'] ?? []) === [] && (int) ($a['or'] ?? 0) === 0 ? ' : rien à prendre'
                        : ' : '.implode(', ', array_filter([
                            ...array_map('strval', (array) ($a['objets'] ?? [])),
                            (int) ($a['or'] ?? 0) > 0 ? ((int) $a['or']).' pièces d\'or' : null,
                        ]))),
                'ton' => 'tresor',
            ]],
            'entree_donjon' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' entre dans le donjon par la porte d\'entrée',
                'ton' => 'info',
            ]],
            'fausse_sortie' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' pousse la porte de sortie : c\'est une fausse porte, peinte sur le mur — elle ne s\'ouvre pas',
                'ton' => 'echec',
            ]],
            'acheter_etal' => [[
                'texte' => ($a['personnage']['nom'] ?? $acteurNom).' achète '.($a['nom'] ?? 'un objet').' au marché souterrain ('.(int) ($a['prix'] ?? 0).' po)',
                'ton' => 'tresor',
            ]],
            'vendre_etal' => [[
                'texte' => ($a['personnage']['nom'] ?? $acteurNom).' vend '.($a['nom'] ?? 'un objet').' au marché souterrain (+'.(int) ($a['prix'] ?? 0).' po)',
                'ton' => 'tresor',
            ]],
            'vague_tournoi' => [[
                'texte' => 'Vague '.(int) ($a['numero'] ?? 2).' : '.implode(', ', (array) ($a['monstres'] ?? [])).' entrent dans l\'arène',
                'ton' => 'subit',
            ]],
            'salles_activees' => [[
                // Jamais vide : sans salle cachée habitée, `ActivationSalles::auTourDuMJ()` ne lance ni n'annonce rien.
                'texte' => 'Zargon lance le dé ('.(int) ($a['de'] ?? 0).') : '
                    .implode(' ; ', array_map(fn ($s) => implode(', ', (array) ($s['monstres'] ?? [])).' se lèvent', (array) ($a['salles'] ?? []))),
                'ton' => 'subit',
            ]],
            'saut_contrebas' => [[
                'texte' => ($a['nom'] ?? 'Le héros').' saute dans la salle en contrebas et perd '.(int) ($a['pv_body_perdus'] ?? 0).' point(s) de Corps'
                    .(! empty($a['tombe']) ? ' — il tombe' : ''),
                'ton' => 'degats',
            ]],
            'reserve_entree' => [[
                'texte' => ($a['monstre'] ?? 'Une figure').' surgit de la zone hors du plateau'
                    .((int) ($a['restants'] ?? 0) > 0 ? ' ('.(int) $a['restants'].' attendent encore)' : ''),
                'ton' => 'subit',
            ]],
            'etage' => [[
                'texte' => 'Étage '.(int) ($a['numero'] ?? 2).' sur '.(int) ($a['total'] ?? 2).(($a['titre'] ?? '') !== '' ? ' : '.$a['titre'] : '')
                    .' — la salle se transforme, de nouveaux adversaires se dressent',
                'ton' => 'subit',
            ]],
            'flamme_de_zargon' => [[
                'texte' => 'Flamme de Zargon : Zargon annonce '.implode(' ou ', array_map('intval', (array) ($a['nombres'] ?? [])))
                    .(! empty($a['eau']) ? ' (Eau de Guérison : un seul chiffre)' : '').', le dé donne '.(int) ($a['de'] ?? 0).' — '
                    .($a['nom'] ?? 'la figure').(! empty($a['epargne']) ? ' est épargnée' : ' est consumée par les flammes'),
                'ton' => ! empty($a['epargne']) ? 'info' : 'succes',
            ]],
            'magie_dissipee' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' entre dans une salle sans magie : '.implode(', ', (array) ($a['sorts'] ?? [])).' se dissipe(nt)',
                'ton' => 'subit',
            ]],
            'chemin_impose' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' est entraîné le long du chemin : '.(int) ($a['cases'] ?? 0).' cases (tour '
                    .(int) ($a['tour'] ?? 1).') — son déplacement est pris, il peut encore agir',
                'ton' => 'subit',
            ]],
            'objet_jete' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' jette '.($a['objet'] ?? 'l\'objet').' dans la fosse',
                'ton' => 'succes',
            ]],
            'porte_frappee' => [[
                'texte' => ! empty($a['bonne'])
                    ? ($a['nom'] ?? $acteurNom).' frappe à la bonne porte : elle s\'ouvre'
                    : ($a['nom'] ?? $acteurNom).' frappe à la porte — '.(! empty($a['reussi']) ? 'on lui répond' : 'personne ne répond')
                        .' ('.(int) ($a['succes'] ?? 0).'/'.(int) ($a['seuil'] ?? 3).' indices)',
                'ton' => ! empty($a['bonne']) || ! empty($a['reussi']) ? 'succes' : 'info',
            ]],
            'assaut_porte' => [[
                'texte' => ($a['monstre'] ?? 'Un monstre').' frappe la porte'.(! empty($a['brisee'])
                    ? ' : elle vole en éclats'
                    : ' : '.(int) ($a['degats'] ?? 0).' dégât(s), '.(int) ($a['pv_restants'] ?? 0).'/'.(int) ($a['pv_max'] ?? 0).' PV'),
                'ton' => ! empty($a['brisee']) ? 'chute' : 'subit',
            ]],
            'retrait_au_contact' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' frappe vite et sans bruit : '.($a['figure'] ?? 'la figure').' disparaît',
                'ton' => 'succes',
            ]],
            'soin_planque' => [[
                'texte' => ($a['personnage']['nom'] ?? $acteurNom).' panse ses plaies à la planque : '.(int) ($a['jet'] ?? 0).' au dé rouge'
                    .(! empty($a['a_repartir']) ? ', à répartir entre le Corps et l\'Esprit'
                        : ' — +'.(int) ($a['corps'] ?? 0).' Corps, +'.(int) ($a['esprit'] ?? 0).' Esprit'),
                'ton' => 'succes',
            ]],
            'repartir_planque' => [[
                'texte' => ($a['personnage']['nom'] ?? $acteurNom).' répartit son soin : +'.(int) ($a['corps'] ?? 0).' Corps, +'.(int) ($a['esprit'] ?? 0).' Esprit',
                'ton' => 'succes',
            ]],
            'labyrinthe_jet' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' s\'enfonce dans le tunnel '.(int) ($a['depuis'] ?? 0).' et lance deux dés : '
                    .implode(' et ', array_map('intval', (array) ($a['des'] ?? []))).' — à lui de choisir',
                'ton' => 'info',
            ]],
            'salle_des_morts' => [['texte' => ($a['monstre'] ?? 'Le mort-vivant').' — la salle des morts : '.(int) ($a['de'] ?? 0)
                .((int) ($a['bonus'] ?? 0) > 0 ? ' + '.(int) $a['bonus'] : '').(! empty($a['epargne']) ? ', il se relève indemne' : ', il tombe'),
                'ton' => ! empty($a['epargne']) ? 'subit' : 'succes']],
            'bonus_porte_secrete' => [['texte' => ($a['nom'] ?? $acteurNom).' surgit par la porte secrète : un dé d\'attaque de plus ce tour-ci', 'ton' => 'succes']],
            'relance_esprit' => [$this->info(($a['nom'] ?? $acteurNom).' relance son jet d\'Esprit (une fois dans la quête)')],
            // Un miroir (lot E4) se traverse : le fil ne dit pas « se glisse » d'une glace.
            'passage_d_un_pas' => [$this->info(($a['nom'] ?? $acteurNom).(! empty($a['miroir']) ? ' traverse le miroir' : ' se glisse par le passage secret'))],
            'bataille_diriger' => [$this->info(($a['nom'] ?? $acteurNom).' prend la tête de '.($a['monstre'] ?? 'un guerrier'))],
            'bataille_coup' => $this->ligneBataille($a),
            'bataille_finie' => [['texte' => ($a['vainqueur'] ?? null) === 'heros'
                ? 'La bataille est gagnée : les guerriers survivants se retournent contre les héros, aux ordres de Zargon'
                : 'Les guerriers dirigés par les héros sont tombés : la bataille est perdue', 'ton' => 'info']],
            'fouille_marqueur' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' : '.mb_strtolower((string) ($a['libelle'] ?? 'fouille')),
                'ton' => 'info',
            ]],
            'objet_repris' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' reprend '.((string) ($a['objet'] ?? 'l\'objet')).', abandonné par le voleur',
                'ton' => 'succes',
            ]],
            'portail' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' franchit le portail '.(int) ($a['depuis'] ?? 0).' et ressort au portail '.(int) ($a['numero'] ?? 0)
                    .((int) ($a['degats'] ?? 0) > 0 ? ' (−'.(int) $a['degats'].' PV)' : '').(! empty($a['fin_de_tour']) ? ' — deuxième passage : son tour s\'arrête' : ''),
                'ton' => (int) ($a['degats'] ?? 0) > 0 ? 'degats' : 'info',
            ]],
            'portail_monstre' => [[
                'texte' => ($a['monstre'] ?? 'Un monstre').' passe le portail '.(int) ($a['depuis'] ?? 0).' et surgit du portail '.(int) ($a['numero'] ?? 0).' !',
                'ton' => 'subit',
            ]],
            'miroir_monstre' => [[
                'texte' => ($a['monstre'] ?? 'Un monstre').' traverse le miroir et ressort de l\'autre côté !',
                'ton' => 'subit',
            ]],
            'labyrinthe_monstre' => [[
                'texte' => ($a['monstre'] ?? 'Un monstre').' s\'engouffre dans le tunnel '.(int) ($a['depuis'] ?? 0).' et surgit du labyrinthe !',
                'ton' => 'subit',
            ]],
            'labyrinthe_sortie' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' garde le '.(int) ($a['de'] ?? 0).' et ressort '
                    .(($a['vers'] ?? '') === 'sortie' ? 'à la sortie du labyrinthe' : 'par le tunnel '.(int) ($a['de'] ?? 0)),
                'ton' => 'info',
            ]],
            'mur_illusoire' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' tend la main vers le mur : il ondoie et se dissipe — ce n\'était qu\'une illusion',
                'ton' => 'succes',
            ]],
            'glissade' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' glisse tout au long de la pente'.(! empty($a['bloque'])
                    ? ' et bute avant la case d\'arrivée'.(isset($a['percute']) ? ' : '.$a['percute']['nom'].((int) $a['percute']['degats'] > 0
                        ? ' encaisse '.(int) $a['percute']['degats'].' point(s) de Corps' : ' n\'est pas blessé') : '')
                    : ' jusqu\'en bas').' — son déplacement est fini, son action reste',
                'ton' => 'subit',
            ]],
            'relevement' => [[
                'texte' => ($a['de'] ?? 'La figure').' se relève aussitôt : '.($a['en'] ?? 'une autre créature').' se dresse à sa place',
                'ton' => 'subit',
            ]],
            'pont_de_corde' => [[
                'texte' => ! empty($a['glisse'])
                    ? ($a['nom'] ?? $acteurNom).' perd pied sur le pont de corde (dé : '.(int) ($a['de'] ?? 0).') et s\'y agrippe : tour terminé, sans défense jusqu\'à son prochain tour'
                    : ($a['nom'] ?? $acteurNom).' passe le pont de corde d\'un pas sûr (dé : '.(int) ($a['de'] ?? 0).')',
                'ton' => ! empty($a['glisse']) ? 'subit' : 'info',
            ]],
            'crevasse' => [[
                'texte' => match ($a['issue'] ?? 'sauf') {
                    'perdu' => ($a['nom'] ?? $acteurNom).' glisse dans la crevasse… et disparaît à jamais',
                    'au_bord' => ($a['nom'] ?? $acteurNom).' glisse dans la crevasse et s\'effondre au bord, à terre',
                    'ramene' => ($a['nom'] ?? $acteurNom).' glisse sur le rebord (−1 PV) et se rattrape : retour à l\'entrée, tour terminé',
                    default => ($a['nom'] ?? $acteurNom).' garde l\'équilibre sur le rebord de la crevasse',
                },
                'ton' => in_array($a['issue'] ?? 'sauf', ['perdu', 'au_bord'], true) ? 'chute' : (($a['issue'] ?? 'sauf') === 'ramene' ? 'degats' : 'info'),
            ]],
            'recompense_perdue' => [[
                'texte' => ($a['raison'] ?? 'captif') === 'condition'
                    ? 'La condition de la récompense n\'est pas remplie : elle n\'est pas versée'
                    : 'Le captif n\'a pas été ramené vivant : la récompense promise n\'est pas versée',
                'ton' => 'echec',
            ]],
            'porte_teleporte' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' saisit la poignée : la porte reste close, et un tourbillon l\'emporte'
                    .(($a['arrivee'] ?? null) !== null ? ' ('.implode(' + ', (array) ($a['des'] ?? [])).' = '.(int) $a['total'].')' : ''),
                'ton' => 'info',
            ]],
            'sortie_verrouillee' => [[
                'texte' => ($a['nom'] ?? $acteurNom).(($a['verrou'] ?? null) === 'pierre'
                    ? ' cogne la porte de sortie : '.(int) ($a['cranes'] ?? 0).' crâne(s), elle tient bon'
                    : ' tente de passer la porte de sortie : '.implode(' + ', (array) ($a['faces'] ?? [])).' = '.(int) ($a['total'] ?? 0)
                        .', il fallait '.(($a['comparaison'] ?? null) === 'strict' ? 'moins de ' : 'au plus ').(int) ($a['valeur'] ?? 0)
                        .' — la porte reste close, son tour s\'achève'),
                'ton' => 'echec',
            ]],
            'sortie_en_personne' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' quitte le donjon par '.(($a['par'] ?? 'escalier') === 'porte' ? 'la porte de sortie' : 'l\'escalier')
                    .((int) ($a['restants'] ?? 0) === 0 ? ' — plus personne ne reste dans le donjon' : ''),
                'ton' => 'succes',
            ]],
            'soin_allie' => $this->soinAllie($a, $acteurNom),
            'tresor_tournoi' => [[
                'texte' => ($a['nom'] ?? $acteurNom).' fouille le coffre ('.implode(' + ', (array) ($a['des'] ?? [])).' = '.(int) ($a['total'] ?? 0).') : '
                    .match ($a['issue'] ?? '') {
                        'piege' => ($a['piege'] ?? 'un piège').' ! −'.(int) ($a['degats'] ?? 0).' PV',
                        'objet' => ($a['nom_objet'] ?? 'un objet').' trouvée',
                        default => (int) ($a['or'] ?? 0).' pièces d\'or',
                    },
                'ton' => ($a['issue'] ?? '') === 'piege' ? 'subit' : 'tresor',
            ]],
            'trophee_ramasse' => [$this->info(($a['nom'] ?? $acteurNom).' ramasse '.implode(', ', (array) ($a['tuiles'] ?? []))
                .' — '.(($a['camp'] ?? '') === 'defender' ? 'réserve du Defender' : 'réserve du Challenger'))],
            'trophee_potion' => [['texte' => ($a['nom'] ?? $acteurNom).' boit une potion de trophée (+'.(int) ($a['soin'] ?? 0).' PV)', 'ton' => 'succes']],
            'trophee_combat' => [$this->info(($a['nom'] ?? $acteurNom).' joue '.($a['tuile'] ?? 'une tuile trophée')
                .(isset($a['effet']) ? ' — '.$a['effet'] : ''))],
            'trophee_elan' => [$this->info(($a['nom'] ?? $acteurNom).' défausse '.($a['tuile'] ?? 'une tuile').' : +'.(int) ($a['cases'] ?? 2).' cases')],
            // MONSTER VS MONSTER (lot A9c) : une figure dirigée par un joueur frappe une figure du camp adverse.
            'attaque_mvm' => [[
                'texte' => ($a['attaquant'] ?? $acteurNom).' frappe '.($a['cible'] ?? 'une figure').' : '
                    .(int) ($a['touches'] ?? 0).' touche(s), '.(int) ($a['boucliers'] ?? 0).' bouclier(s) — '
                    .(! empty($a['cible_vaincue']) ? 'vaincue !' : '−'.(int) ($a['degats'] ?? 0).' PV'),
                'ton' => ! empty($a['cible_vaincue']) ? 'succes' : 'info',
            ]],
            'attente_mvm' => [$this->info(($a['nom'] ?? $acteurNom).' termine son activation')],
            // ARÈNE, lot T5 : le combattant SEUL prend une manœuvre de base après l'activation adverse (F9528 p. 16).
            'manoeuvre_solo' => [$this->info(($a['nom'] ?? $acteurNom).', seul en lice, prend une manœuvre de base'
                .(($a['camp'] ?? '') === 'challenger' ? ' : se déplacer ou frapper à 2 dés' : ''))],
            'concentration', 'sacrifice_sort' => $this->sortRecupere($a, $acteurNom),
            'tunnelier' => $this->tunnelier($acteurNom),
            's_ecarter_du_bloc' => $this->ecartDuBloc($a, $acteurNom),
            'pousser_vent' => $this->poussePeVent($a, $acteurNom),
            // SABLES MOUVANTS (F7539 p. 29) : un saut raté enlise, un objet quitte le sac, un héros
            // peut tomber — autant d'effets automatiques qu'aucune autre ligne ne dirait.
            'saut_sables' => $this->sautSables($a, $acteurNom),
            'defausse_sables' => $this->defausseSables($a, $acteurNom),
            'anneau_de_sort' => [[
                'texte' => "{$acteurNom} confie ".($a['sort']['nom'] ?? 'un sort').' à son Anneau de Sort : il pourra le lancer deux fois',
                'ton' => 'info',
            ]],
            'sortie_sables' => $this->sortieSables($a, $acteurNom),
            // FOSSE LONGUE (p. 6) : se hisser hors du trou, ou n'y pas parvenir — un dé rouge, 5 ou 6.
            'sortie_fosse' => $this->sortieFosse($a, $acteurNom),
            'retraite' => $this->vote($a, $acteurNom, 'propose de battre en retraite'),
            'sortie' => $this->vote($a, $acteurNom, 'propose de quitter le donjon'),
            'poussee' => $this->poussee($a, $acteurNom),
            'ouvrir_porte' => $this->ouvrirPorte($a, $acteurNom),
            'oracle_salle' => $this->oracleSalle($a, $acteurNom),
            'lacher_souris' => $this->lacherSouris($a, $acteurNom),
            'detacher_rejetons' => $this->detacherRejetons($a, $acteurNom),
            'briser_glace' => $this->briserGlace($a),
            'deplacement_allie' => $this->allie($a, 'se déplace'),
            'attente_allie' => $this->allie($a, 'attend'),
            'sbire_controle' => $this->sbireControle($a),
            'captif_libere' => $this->captifLibere($a),
            'captif_repris' => $this->captifRepris($a),
            'captif_perdu' => $this->captifPerdu($a),
            'commandement_sans_effet', 'commandement_sans_cible', 'commandement_deplacement', 'commandement_attaque' => $this->commandement($a),
            'deplacement_monstre' => $this->deplacementMonstre($a),
            'repli_tireur' => $this->repliTireur($a),
            'monstre_reveille' => $this->monstreReveille($a),
            'monstre_s_eveille' => $this->monstreSEveille($a),
            'attaque_mind_monstre' => $this->attaqueMindMonstre($a),
            'monstre_enfume' => [$this->info(($a['monstre'] ?? 'Le monstre').' tousse dans la fumée — il passe son tour')],
            'monstre_enchaine' => [$this->info(($a['monstre'] ?? 'Le monstre').' est enchaîné — il ne bouge ni n\'attaque ce tour')],
            'etreinte_maintenue' => $this->etreinteMaintenue($a),
            'frappe_de_zone' => $this->frappeDeZone($a),
            'apparition_a_la_vue' => $this->apparitionALaVue($a),
            'filet_silencieux' => $this->filetSilencieux($a),
            'souffle_du_construit' => $this->souffleDuConstruit($a),
            'vrille_posee' => $this->vrillePosee($a),
            'charge' => $this->attaqueMonstre($a, charge: true),
            'capacite_dread' => $this->capaciteDread($a),
            'spawn' => $this->spawn($a),
            'rejeton_accroche' => $this->rejetonAccroche($a),
            'regeneration' => $this->regeneration($a),
            'vol_objet' => $this->volObjet($a),
            'objet_perdu' => $this->objetPerdu($a),
            'pieges_detectes', 'portes_secretes_revelees' => $this->detectionEnVue($a),
            'piege_ignore' => $this->piegeDeclenche($a, $acteurNom),
            // Ses sous-actions sont étalées par `ligneAction()` (`actionsImbriquees`).
            'actions_composites' => [],
            default => $this->typeNonAnnonce($a),
        };
    }

    /**
     * Un type qu'AUCUN arm ne connaît : jamais le silence.
     *
     * Un type déclaré muet dans {@see self::TYPES} (chaîne = la raison écrite) ou
     * absent de tout payload (`type` null : un résultat sans action) rend zéro
     * ligne. Tout autre type est un effet que personne n'a décidé de taire : le
     * fil dit qu'il s'est produit, et le journal d'application le consigne pour
     * qu'un test le rattrape.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    /**
     * LA PAUSE À LA RÉVÉLATION (lot E4, remarque 2, suite, 2026-12-03) : le pas qui fait voir une zone neuve arrête la marche sur sa
     * case. Le fil le dit — « X découvre … : il s'arrête pour regarder » —, sans quoi l'arrêt paraîtrait un bug. La décision est
     * celle du serveur (`pause_revelation`), le fil ne la recalcule pas.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function pauseRevelation(array $a, string $acteurNom): array
    {
        $pause = $a['pause_revelation'] ?? null;
        if (! is_array($pause)) {
            return [];
        }

        $decouvert = [];
        $nombreSalles = count((array) ($pause['salles'] ?? []));
        if ($nombreSalles > 0) {
            $decouvert[] = $nombreSalles === 1 ? 'une salle' : "{$nombreSalles} salles";
        }
        if ((int) ($pause['cases_couloir'] ?? 0) > 0) {
            $decouvert[] = 'du couloir';
        }

        return [$this->info("{$acteurNom} découvre ".(implode(' et ', $decouvert) ?: 'du nouveau').' : il s\'arrête pour regarder')];
    }

    private function typeNonAnnonce(array $a): array
    {
        $type = $a['type'] ?? null;

        if (! is_string($type) || (isset(self::TYPES[$type]) && self::TYPES[$type] !== true)) {
            return [];
        }

        try {
            Log::warning('JournalCombat : type d\'action sans phrase', ['type' => $type]);
        } catch (\Throwable) {
            // Hors application (test unitaire pur) : la ligne de repli suffit.
        }

        return [$this->info("Un effet automatique vient de se produire ({$type})")];
    }

    /**
     * La SÉANCE d'échange, dans les deux sens (doc 01 §7). Une seule action,
     * donc une seule ligne — mais elle doit dire QUOI a circulé, sinon elle ne
     * vaut pas mieux que le silence.
     *
     * @param  array<string, mixed>  $a
     */
    private function echange(array $a, string $acteurNom): string
    {
        $allie = (string) ($a['avec'] ?? 'un allié');
        $donne = $this->pieces($a['donne'] ?? []);
        $recu = $this->pieces($a['recu'] ?? []);

        // Les trois cas réels : on donne, on prend, ou l'on troque. Le troc est
        // le seul que le don unidirectionnel ne savait pas dire.
        if ($donne !== '' && $recu !== '') {
            return "{$acteurNom} échange avec {$allie} : il donne {$donne}, il reçoit {$recu}";
        }

        if ($donne !== '') {
            return "{$acteurNom} donne {$donne} à {$allie}";
        }

        if ($recu !== '') {
            return "{$acteurNom} reçoit {$recu} de {$allie}";
        }

        // Le résolveur refuse une séance vide ; si la ligne arrive quand même,
        // elle le dit plutôt que d'inventer un transfert.
        return "{$acteurNom} ouvre son sac avec {$allie} — rien ne change de main";
    }

    /**
     * « Épée large », « 2 Fioles de soin », « Épée large et 2 Fioles de soin ».
     *
     * @param  mixed  $liste  list<array{objet: string, quantite: int}>
     */
    private function pieces(mixed $liste): string
    {
        $noms = [];

        foreach ((array) $liste as $piece) {
            $nom = (string) ($piece['objet'] ?? '');

            if ($nom === '') {
                continue;
            }

            // ⚠ « Fiole de soin ×2 », jamais « 2 Fioles de soin » : pluraliser
            // un nom de catalogue demanderait de connaître son nombre ET son
            // genre, qui ne sont nulle part en base — même piège que le genre
            // d'un héros, que `DonObjet` contourne déjà en tournant ses phrases
            // sans pronom. La notation `×` est en plus celle que le menu
            // emploie déjà pour une pile (`detail`), donc rien de neuf à lire.
            $quantite = (int) ($piece['quantite'] ?? 1);
            $noms[] = $quantite > 1 ? "{$nom} ×{$quantite}" : $nom;
        }

        if ($noms === []) {
            return '';
        }

        // Le dernier se rattache par « et » : une énumération à virgules seules
        // se lit mal dans un fil qu'on parcourt en pleine partie.
        $dernier = array_pop($noms);

        return $noms === [] ? $dernier : implode(', ', $noms).' et '.$dernier;
    }

    /**
     * Des figures nommées, les identiques regroupées (« Squelette ×2 et Gobelin ») — l'errant multiple (lot E1).
     *
     * @param  list<string>  $noms
     */
    private static function figuresGroupees(array $noms): string
    {
        $parts = [];
        foreach (array_count_values($noms) as $nom => $n) {
            $parts[] = $n > 1 ? "{$nom} ×{$n}" : (string) $nom;
        }
        $dernier = array_pop($parts);

        return $parts === [] ? (string) $dernier : implode(', ', $parts).' et '.$dernier;
    }

    /**
     * Un sort de Dread — la seule famille d'actions qui puisse frapper cinq
     * héros, n'en frapper aucun, soigner, invoquer ou faire disparaître son
     * lanceur. Une ligne d'annonce, puis une ligne par victime.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function sortDread(array $a, string $acteurNom): array
    {
        $nom = $a['sort'] ?? 'un sort';
        $lignes = [];

        // LE LANCEUR, pas l'acteur du fil : en direct `$acteurNom` est le HÉROS qui vient
        // de jouer, à la reconnexion c'est le sorcier — d'où « Maître des orages — »
        // devant Foudroiement et rien devant Tremblement de terre (verdict Morcar
        // 2026-10-09 §2). `MoteurDread::signerLanceur()` publie le nom une fois ;
        // à défaut (événement ancien), l'acteur de l'événement fait foi.
        $acteurNom = (string) ($a['lanceur']['nom'] ?? $acteurNom);

        // L'EN-TÊTE, identique pour TOUS les sorts de Dread qui frappent des héros :
        // une ligne « <Lanceur> — <Sort> » (+ « : N héros pris dans le sort » quand ils
        // sont plusieurs), puis une ligne par victime. Une victime unique n'y échappe
        // pas : « Foudroiement frappe Thora » ne dit pas QUI frappe.
        $entete = fn (int $n): array => $this->info("{$acteurNom} — {$nom}".($n > 1 ? " : {$n} héros pris dans le sort" : ''));

        // SORCIERS DE MORCAR (vague 2A) — chaque effet automatique se DIT.
        // Mur magique : une POSE, comme le Mur de Glace, mais sur le mobilier.
        if (! empty($a['mur_magique'])) {
            return [[
                'texte' => "{$acteurNom} — {$nom} : un ".mb_strtolower((string) ($a['mobilier']['nom'] ?? 'mur magique')).' se dresse sur deux cases',
                'ton' => 'info',
            ]];
        }

        // Ouragan : le héros est jeté en arrière — d'où, vers où, et ce qu'il a heurté.
        if (isset($a['repousse'])) {
            $r = $a['repousse'];
            $lignes = [[
                'texte' => "{$nom} balaie {$r['nom']} sur ".(int) ($r['cases'] ?? 0).' case(s)',
                'ton' => 'subit',
            ]];

            foreach ((array) ($r['declenchements'] ?? []) as $declenchement) {
                if (is_array($declenchement)) {
                    foreach ($this->ligneType($declenchement, $declenchement['personnage']['nom'] ?? $r['nom']) as $ligne) {
                        $lignes[] = $ligne;
                    }
                }
            }

            return $lignes;
        }

        // Désapprentissage : un sort perdu pour la quête.
        if (isset($a['oubli'])) {
            return [[
                'texte' => "{$nom} : ".($a['oubli']['cible']['nom'] ?? 'un lanceur').' oublie « '.($a['oubli']['sort_oublie'] ?? 'un sort').' » pour le reste de la quête',
                'ton' => 'subit',
            ]];
        }

        // Relève des morts : un sort lancé HORS TOUR, sans action.
        if (($a['reaction'] ?? null) === 'mort_de_monstre') {
            return [[
                'texte' => "{$acteurNom} — {$nom} (sans action) : ".($a['releve']['monstre'] ?? 'un monstre abattu').' se relève en squelette',
                'ton' => 'mort',
            ]];
        }

        // WIZARDS OF MORCAR, Orc Warcaster et Artificer (vague 2B) : chaque
        // effet automatique se DIT — le buff de faction, le tour double, les
        // états du lanceur, la réaction à 0 PV.
        if (isset($a['renforts'])) {
            $r = (array) $a['renforts'];
            $creatures = (array) ($r['creatures'] ?? []);
            $volee = ($r['volee'] ?? '') === 'defense' ? 'de défense' : 'd\'attaque';

            return [[
                'texte' => "{$acteurNom} — {$nom} : +{$r['des']} dé {$volee} pour ".($creatures === [] ? 'lui seul' : implode(', ', $creatures))
                    .(($r['duree'] ?? '') === 'prochain_tour_lanceur' ? ' jusqu\'à son prochain tour' : ', ce tour seulement'),
                'ton' => 'info',
            ]];
        }

        if (isset($a['double_tour'])) {
            return [[
                'texte' => "{$acteurNom} — {$nom} : ".($a['double_tour']['monstre'] ?? 'un orque').' se déchaîne — il se déplace et attaque DEUX FOIS',
                'ton' => 'degats',
            ]];
        }

        if (isset($a['amelioration'])) {
            $am = (array) $a['amelioration'];

            return [[
                'texte' => isset($am['jetons_ombre'])
                    ? "{$acteurNom} — {$nom} : {$am['jetons_ombre']} jetons d'ombre l'enveloppent — chacun absorbera un coup entier"
                    : "{$acteurNom} — {$nom} : +{$am['bonus_attaque']} dés d'attaque, jusqu'à un coup qui ne blesse pas",
                'ton' => 'info',
            ]];
        }

        if (($a['reaction'] ?? null) === 'zero_pv_du_lanceur') {
            $lignes[] = ['texte' => "{$acteurNom} tombe — et invoque {$nom} en réponse (dé {$a['de']})", 'ton' => 'mort'];

            if (($a['issue'] ?? '') === 'ignoree') {
                $lignes[] = $this->info('Les puissances du Dread ne répondent pas');
            } elseif (($a['issue'] ?? '') === 'invoque') {
                $lignes[] = ['texte' => 'Une Gargouille jaillit de la place du sorcier', 'ton' => 'degats'];
            } else {
                $lignes[] = ['texte' => 'L\'air se glace : chaque héros du lieu perd 2 PV', 'ton' => 'subit'];

                foreach ((array) ($a['resultats'] ?? []) as $r) {
                    $lignes[] = ['texte' => ($r['cible']['nom'] ?? 'Un héros').' perd '.($r['degats'] ?? 0).' PV'
                        .(! empty($r['cible_tombee']) ? ' et tombe !' : ''), 'ton' => ! empty($r['cible_tombee']) ? 'chute' : 'subit'];
                }
            }

            return $lignes;
        }

        if (isset($a['drain'])) {
            $lignes[] = $this->info("{$acteurNom} — {$nom} : draine la vie du lieu (+{$a['drain']['pv_rendus']} PV)");
        }

        // Soin, invocation, réanimation, fuite : une seule ligne suffit, et
        // elle doit dire ce qui vient de changer sur le plateau.
        if (isset($a['soin'])) {
            $cible = ! empty($a['sur_soi']) ? 'lui-même' : ($a['cible']['nom'] ?? 'un des siens');

            return [$this->info("{$acteurNom} — {$nom} : soigne {$cible} (+{$a['soin']} PV)")];
        }

        if (isset($a['invoques'])) {
            $compte = count((array) $a['invoques']);

            return [[
                'texte' => $compte === 0
                    ? "{$acteurNom} — {$nom} : l'appel reste sans réponse"
                    : "{$acteurNom} — {$nom} : {$compte} créature".($compte > 1 ? 's' : '').' surgi'.($compte > 1 ? 'ssent' : 't'),
                'ton' => $compte === 0 ? 'echec' : 'degats',
            ]];
        }

        if (isset($a['releves'])) {
            $compte = count((array) $a['releves']);

            return [[
                'texte' => $compte === 0
                    ? "{$acteurNom} — {$nom} : aucun mort ne se relève"
                    : "{$acteurNom} — {$nom} : {$compte} mort".($compte > 1 ? 's' : '').' se relève'.($compte > 1 ? 'nt' : '').' !',
                'ton' => $compte === 0 ? 'echec' : 'mort',
            ]];
        }

        if (isset($a['vers'])) {
            return [$this->info("{$acteurNom} — {$nom} : il se dérobe et disparaît")];
        }

        // Mur de Glace (plan glace phase 2) : pas de victime, une POSE. Sans
        // cette ligne, une case bloquant le couloir apparaîtrait sur la table
        // sans que le fil du combat n'en dise un mot — le même défaut que le
        // piège muet de 2026-08-05.
        if (isset($a['cases']) && ! isset($a['resultats'])) {
            $compte = count((array) $a['cases']);

            return [[
                'texte' => $compte === 0
                    ? "{$acteurNom} — {$nom} : la glace ne prend nulle part"
                    : "{$acteurNom} — {$nom} : {$compte} case".($compte > 1 ? 's' : '').' de glace pleine se dresse'.($compte > 1 ? 'nt' : ''),
                'ton' => $compte === 0 ? 'echec' : 'info',
            ]];
        }

        // Patinage (plan glace phase 2) : le lanceur se déplace, il ne blesse
        // personne — l'arrivée est ce qui doit se lire.
        if (isset($a['arrivee'])) {
            return [$this->info("{$acteurNom} — {$nom} : patine sur ".($a['cases_franchies'] ?? 0).' case(s) et jaillit ailleurs')];
        }

        $resultats = (array) ($a['resultats'] ?? []);

        // *Rouille* : la seule ligne du fil qui annonce une perte DÉFINITIVE.
        // Elle doit se lire comme telle — un joueur qui verrait « −1 dé » sans
        // savoir pourquoi chercherait la panne pendant trois tours.
        if (isset($resultats[0]['objet_detruit'])) {
            $victime = $resultats[0]['cible']['nom'] ?? 'un héros';

            return [$entete(1), [
                // Le Vent voleur ARRACHE (`arrache`) une pièce tirée au hasard ; la
                // Rouille ronge la meilleure. Même perte définitive, deux gestes.
                'texte' => ! empty($resultats[0]['arrache'])
                    ? "{$nom} arrache à {$victime} : {$resultats[0]['objet_detruit']} est perdu — définitivement"
                    : "{$nom} ronge {$victime} : {$resultats[0]['objet_detruit']} tombe en poussière — définitivement",
                'ton' => 'mort',
            ]];
        }

        // MIND BURST (Against the Ogre Horde p. 11) : l'opposition de crânes, puis ce que le perdant paie.
        // Avant la branche de *Gel de l'Esprit* juste dessous — les deux publient `pv_mind_apres`.
        if (isset($resultats[0]['ecart_cranes'])) {
            return [$entete(1), ...$this->ligneMindBurst($resultats[0], $nom, $acteurNom)];
        }

        // Gel de l'Esprit (plan glace phase 2) : une jauge de MIND, pas de
        // Body — la ligne générique plus bas lirait `degats` (absent ici,
        // la clé est `degats_mind`) et afficherait « sans dommage » sur un
        // héros au bord de l'évanouissement.
        if (isset($resultats[0]['pv_mind_apres'])) {
            $r = $resultats[0];
            $cible = $r['cible']['nom'] ?? 'un héros';

            // ⚠ `entre_en_choc`, PLUS `cible_tombee` (René, 2026-10-01) : 0
            // Mind met en ÉTAT DE CHOC, il ne fait plus tomber — le héros
            // reste debout, juste réduit à 1 dé d'attaque / 2 de défense /
            // sans d6 de mouvement tant que l'esprit reste vide.
            if (! empty($r['entre_en_choc'])) {
                return [$entete(1), ['texte' => "{$nom} vide l'esprit de {$cible} — il entre en état de choc !", 'ton' => 'chute']];
            }

            return [$entete(1), [
                'texte' => "{$nom} fige l'esprit de {$cible} (Mind {$r['pv_mind_avant']} → {$r['pv_mind_apres']})",
                'ton' => 'subit',
            ]];
        }

        // L'en-tête vaut POUR TOUS (une seule victime comprise) : la ligne de dégâts
        // ne nomme que le sort, jamais qui le lance.
        if ($resultats !== [] || ! empty($a['monstres_touches'])) {
            $lignes[] = $entete(count($resultats));
        }

        foreach ($resultats as $r) {
            $cible = $r['cible']['nom'] ?? 'un héros';

            // MIND LOCK / DOMINATE (Against the Ogre Horde p. 10) : le jet en opposition, les deux volées.
            if (isset($r['cranes_nets'])) {
                $lignes[] = $this->ligneOpposition($r, $nom, $acteurNom);

                continue;
            }

            // MALÉDICTION DU LOUP-GAROU : le dé rouge du lancer (le 6 seul annule) — avant la branche générique des
            // sorts de contrôle, qui ne sait pas dessiner ce dé-là.
            if (array_key_exists('de_malediction', $r)) {
                $lignes[] = $this->ligneDeMalediction($r, $nom, $cible);

                continue;
            }

            // Leach Life : un dé sous le Mind de la cible — le sort ne l'atteint pas.
            if (array_key_exists('touche', $r) && ! $r['touche']) {
                $lignes[] = ['texte' => "{$cible} résiste à {$nom} (dé {$r['de']})", 'ton' => 'pare'];

                continue;
            }

            if (! empty($r['absorbe'])) {
                $lignes[] = ['texte' => "{$cible} absorbe {$nom}", 'ton' => 'pare'];

                continue;
            }

            // Gardée (Forge du Nain) : l'armure absorbe le PREMIER état de ce
            // combat — ce n'est ni une résistance mentale ni un raté, et le
            // dire autrement (la branche générique juste en dessous parle de
            // « résiste ») ferait porter au Mind du héros un mérite qui
            // revient à sa pièce d'équipement.
            if (! empty($r['garde_par_forge'])) {
                $lignes[] = ['texte' => "{$cible} — Gardée absorbe le premier ".($a['condition'] ?? 'effet')." de {$nom}", 'ton' => 'pare'];

                continue;
            }

            // Sort de CONTRÔLE : il pose une condition, il ne blesse pas.
            if (array_key_exists('effet_applique', $r) && ! isset($r['degats'])) {
                $condition = (string) ($r['condition'] ?? $a['condition'] ?? 'affecté');
                $rupture = is_array($r['rupture_immediate'] ?? null) ? $r['rupture_immediate'] : null;
                $desRupture = empty($rupture['faces']) ? '' : ' · dés de rupture '.implode(', ', (array) $rupture['faces']);

                // ⚠ « Résiste » ne dit pas la vérité d'un sort qui a PRIS puis cédé : la
                // victime s'est endormie… et s'est libérée aussitôt (rupture immédiate,
                // un 6). Le dire autrement donnait un héros indemne sans explication.
                $ligne = match (true) {
                    ! empty($r['effet_applique']) => ['texte' => "{$cible} subit {$nom} — {$condition}{$desRupture}", 'ton' => 'subit'],
                    ! empty($rupture['rompu']) => ['texte' => "{$cible} subit {$nom} ({$condition})… puis s'en libère aussitôt{$desRupture}", 'ton' => 'pare'],
                    default => ['texte' => "{$cible} résiste à {$nom}", 'ton' => 'pare'],
                };

                // ⚠ LE JET DE MIND QUI DÉCIDE DE CETTE LIGNE N'ÉTAIT DESSINÉ
                // NULLE PART (René, 2026-09-24) : `ruptureSortDread()` lisait
                // déjà `faces` pour BRISER une condition après coup, en texte
                // brut — jamais au moment où le sort FRAPPE, qui est ici.
                if (($des = $this->desJetUnilateral($r, $cible)) !== null) {
                    $ligne['des'] = $des;
                }

                $lignes[] = $ligne;

                continue;
            }

            $degats = (int) ($r['degats'] ?? 0);

            if (! empty($r['cible_tombee'])) {
                $ligne = ['texte' => "{$nom} terrasse {$cible} !", 'ton' => 'chute'];
            } elseif ($degats > 0) {
                $ligne = ['texte' => "{$nom} frappe {$cible} (−{$degats} PV)", 'ton' => 'subit'];
            } else {
                $ligne = ['texte' => "{$cible} encaisse {$nom} sans dommage", 'ton' => 'pare'];
            }

            // Boule de Flammes du MJ (`des_rouges`, MoteurDread::degatsInfliges()) —
            // même défaut, même correctif que la version héros de ce sort :
            // « one rule, both sides » vaut aussi pour le silence qui allait
            // avec. Le dé à paliers de *Canaliser l'Effroi* est lancé par le SORCIER : la ligne le nomme.
            if (($des = $this->desJetUnilateral($r, $cible)) !== null) {
                $des['attaquant'] ??= $acteurNom;
                $ligne['des'] = $des;
            }

            $lignes[] = $ligne;

            // BRASSARD DE GLACE (2026-11-12) : la réduction d'un coup de Dread se DIT, nommée par la pièce qui la porte.
            // Un dégât plus faible sans explication serait un effet automatique inannoncé. Une ligne par modificateur.
            foreach ((array) ($r['modificateurs'] ?? []) as $modificateur) {
                $lignes[] = ['texte' => "{$cible} : {$modificateur['source']} réduit le coup de ".abs((int) $modificateur['valeur']), 'ton' => 'pare'];
            }
        }

        foreach ((array) ($a['monstres_touches'] ?? []) as $m) {
            $lignes[] = [
                'texte' => ($m['monstre'] ?? 'Une créature').' est prise dans '.$nom.' (−'.($m['degats'] ?? 0).' PV)'
                    .(! empty($m['vaincu']) ? ' — elle tombe !' : ''),
                'ton' => ! empty($m['vaincu']) ? 'mort' : 'degats',
            ];
        }

        // Foudroiement / Tremblement de terre arrêtés par un mur magique : le sort
        // ET le mur disparaissent (carton p. 10).
        if (isset($a['mur_annule'])) {
            $lignes[] = [
                'texte' => "{$nom} rencontre ".mb_strtolower((string) ($a['mur_annule']['nom'] ?? 'un mur magique'))
                    .' : le sort et le mur s\'annulent',
                'ton' => 'info',
            ];
        }

        return $lignes === [] ? [$this->info("{$acteurNom} lance {$nom}")] : $lignes;
    }

    /**
     * La tentative de rupture jouée au début du tour d'un héros.
     *
     * ⚠ Elle se dit même quand elle ÉCHOUE, et c'est tout l'intérêt : sans
     * cette ligne, un héros endormi verrait passer trois rounds sans savoir
     * qu'on lance des dés pour lui à chaque fois.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function ruptureSortDread(array $a): array
    {
        $nom = $a['nom'] ?? 'Le héros';
        $condition = $a['condition'] ?? 'le sort';
        $des = empty($a['faces']) ? '' : ' · '.implode(', ', (array) $a['faces']);

        return [empty($a['rompu'])
            ? ['texte' => "{$nom} ne parvient pas à briser {$condition}{$des}", 'ton' => 'echec']
            : ['texte' => "{$nom} brise {$condition} !{$des}", 'ton' => 'succes']];
    }

    /**
     * Un Mur de Glace fond (le lanceur ne le voit plus) ou vole en éclats
     * (5 crânes cumulés) — plan glace phase 2. Les deux raisons se lisent
     * différemment : la première n'est pas une victoire du groupe, la
     * seconde en est une.
     *
     * @param  array<string, mixed>  $a
     * @return array{texte: string, ton: string}
     */
    private function glaceDissipee(array $a): array
    {
        $compte = count((array) ($a['cases'] ?? []));
        $pluriel = $compte > 1 ? 's' : '';

        if (($a['raison'] ?? null) === 'brisee') {
            return ['texte' => "Le mur de glace se fissure et s'effondre en éclats — {$compte} case{$pluriel} de moins", 'ton' => 'succes'];
        }

        return ['texte' => ($a['monstre'] ?? 'La créature')." ne voit plus sa glace — {$compte} case{$pluriel} fond".($compte > 1 ? 'ent' : ''), 'ton' => 'info'];
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function attaqueHeros(array $a, string $acteurNom): array
    {
        return $this->attaqueOffensive($acteurNom, $a);
    }

    /**
     * Attaque d'un héros OU d'un allié contre un monstre (même forme de payload).
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function attaqueOffensive(string $attaquant, array $a): array
    {
        $cible = $a['cible']['nom'] ?? 'la cible';
        $degats = (int) ($a['degats'] ?? 0);
        $des = $this->detailDes($a);
        $forge = $this->suffixeForge($a);
        $oracle = $this->suffixeOracle($a)
            // OBSCURITÉ MAGIQUE (mode classique, lot K6) : le malus a joué — un effet automatique que rien n'annonce est
            // injouable. Clé présente seulement quand il a joué.
            .(! empty($a['obscurite']) ? ' — dans l\'obscurité magique (−'.(int) $a['obscurite'].' dés)' : '');

        // REDDITION (lot E2) : la figure se rend au contact et s'enfuit — l'attaque n'a rien blessé.
        if (is_array($a['reddition_auteur'] ?? null)) {
            $r = $a['reddition_auteur'];

            return [['texte' => ($r['nom'] ?? $cible).' se rend et s\'enfuit'.(! empty($r['objet']) ? ", laissant {$r['objet']} à {$attaquant}" : ''), 'ton' => 'succes']];
        }
        // BROUILLARD VIVANT (lot E2) : l'attaque a frappé un leurre de brume.
        if (! empty($a['brouillard']['leurre'])) {
            return [['texte' => "{$attaquant} frappe une illusion de brume : le coup se perd dans le brouillard", 'ton' => 'echec']];
        }

        // Un TIR se dit, quel que soit l'archer : héros (arc, arbalète, arme jetée), allié,
        // mercenaire. Le serveur publie `portee`, le même champ que celui de l'attaque d'un
        // monstre — UN seul prédicat (`estUnTir()`), pas une seconde lecture de la clé.
        $tire = self::estUnTir($a);

        if (! empty($a['cible_vaincue'])) {
            return [['texte' => $tire
                ? "{$attaquant} terrasse {$cible} d'un tir !{$des}{$forge}{$oracle}"
                : "{$attaquant} terrasse {$cible} !{$des}{$forge}{$oracle}", 'ton' => 'mort']];
        }

        // COUP SANS EFFET (`sans_effet`, `arme_brisee` — `ResolveurTour::frapper()`) : le jet se lit, le coup
        // n'entame rien, et ce qui se brise est DIT — jamais « touche (−0 PV) ». `source` : l'arme ne blesse pas
        // cette créature ; `invulnerable` : aucune arme ne la blesse, et celle qui frappe peut se briser.
        if (! empty($a['sans_effet'])) {
            $lignes = [['texte' => $a['sans_effet'] === 'invulnerable'
                ? "{$attaquant} frappe {$cible} sans l'entamer{$des}{$forge}{$oracle}"
                : "{$attaquant} touche {$cible}, mais cette arme ne le blesse pas{$des}{$forge}{$oracle}", 'ton' => 'pare']];

            if (! empty($a['arme_brisee'])) {
                $lignes[] = ['texte' => "{$attaquant} : {$a['arme_brisee']} se brise !", 'ton' => 'degats'];
            }

            return $lignes;
        }

        // ⚠ `degats` est ce que les DÉS ont produit ; une défense à usage unique du
        // monstre (`reaction_monstre`, lue par `MoteurDegats::infligerAMonstre()`)
        // peut l'annuler en entier. Le fil disait alors « touche Gretzl (−2 PV) »
        // puis « la créature ignore intégralement le coup » — deux phrases
        // contradictoires, les PV n'ayant pas bougé (partie du 2026-10-10). La
        // touche reste dite (les dés l'ont faite), les PV jamais.
        if ($degats > 0 && in_array($a['reaction_monstre'] ?? null, ['ignore_degats_attaque', 'jeton_ombre'], true)) {
            return [['texte' => $tire
                ? "{$attaquant} tire sur {$cible}, mais le tir ne passe pas{$des}{$forge}{$oracle}"
                : "{$attaquant} touche {$cible}, mais le coup ne passe pas{$des}{$forge}{$oracle}", 'ton' => 'pare']];
        }

        if ($degats > 0) {
            return [['texte' => ($tire ? "{$attaquant} tire sur {$cible}" : "{$attaquant} touche {$cible}")." (−{$degats} PV){$des}{$forge}{$oracle}", 'ton' => 'degats']];
        }

        // ⚠ MANQUÉ ≠ PARÉ. Le repli disait « pare » dans les deux cas, et un
        // joueur en concluait que l'armure adverse était trop bonne quand
        // c'étaient ses propres dés qui échouaient (constaté en partie réelle
        // le 2026-08-13 : « Gobelin pare l'assaut de Borin · 0 crâne »).
        return (int) ($a['touches'] ?? 0) === 0
            ? [['texte' => $tire
                ? "{$attaquant} tire sur {$cible} — et le manque{$des}{$forge}{$oracle}"
                : "{$attaquant} manque {$cible}{$des}{$forge}{$oracle}", 'ton' => 'echec']]
            : [['texte' => $tire
                ? "{$cible} pare le tir de {$attaquant}{$des}{$forge}{$oracle}"
                : "{$cible} pare l'assaut de {$attaquant}{$des}{$forge}{$oracle}", 'ton' => 'pare']];
    }

    /**
     * Cette attaque est-elle un TIR ? L'UNIQUE lecture de `portee` pour le fil : héros
     * (arc, arbalète, arme jetée), allié et monstre la partagent. Le serveur décide
     * (`ResolveurTour::frapper()`, `resoudreAttaqueAllie()`, l'attaque de monstre) ; le
     * fil ne devine ni l'arme ni la distance.
     *
     * ⚠ La CHARGE n'est jamais un tir — l'appelant qui la traite l'écarte avant.
     *
     * @param  array<string, mixed>  $a
     */
    public static function estUnTir(array $a): bool
    {
        return ($a['portee'] ?? null) === 'distance';
    }

    /**
     * Ce que la Forge du Nain vient de changer sur CE coup — Perforante
     * (boucliers annulés) et Cruelle (relance consommée). Un effet automatique
     * que rien n'annonce est injouable, et les deux jouent en silence côté
     * dés : sans cette ligne, un joueur verrait un bouclier de moins, ou un
     * jet retenté, sans jamais savoir pourquoi.
     *
     * @param  array<string, mixed>  $a
     */
    private function suffixeForge(array $a): string
    {
        $bouts = [];

        $annules = (int) ($a['boucliers_annules'] ?? 0);
        if ($annules > 0) {
            $bouts[] = "Perforante annule {$annules} bouclier".($annules > 1 ? 's' : '');
        }

        if (! empty($a['cruelle_relance'])) {
            $bouts[] = 'Cruelle relance un dé raté';
        }

        return $bouts === [] ? '' : ' · '.implode(' · ', $bouts);
    }

    /**
     * MALÉDICTION DE L'ORACLE (First Light, FL-Q p. 6, lot C) : Zargon vient
     * de forcer une relance complète de l'échange — un effet automatique que
     * rien n'annonce est injouable, même règle que `suffixeForge()`
     * ci-dessus. `null` (clé absente ou non appliquée) rend une chaîne vide.
     *
     * @param  array<string, mixed>  $a
     */
    private function suffixeOracle(array $a): string
    {
        $detail = (array) ($a['malediction_oracle'] ?? []);

        if ($detail === []) {
            return '';
        }

        return ' · Zargon force une relance (Malédiction de l\'Oracle) — '
            .($detail['garde'] === 'relance' ? 'le nouveau jet est gardé' : 'le jet d\'origine tient bon');
    }

    /**
     * Détail des dés (correctifs C1) : « · 3 ⚔ / 1 🛡 » — crânes touchés vs
     * boucliers du défenseur, quand le payload les porte (attaques et sorts de
     * dégâts). Vide sinon (jets, effets neutres).
     *
     * @param  array<string, mixed>  $a
     */
    private function detailDes(array $a): string
    {
        if (! array_key_exists('touches', $a) || ! array_key_exists('boucliers', $a)) {
            return '';
        }

        $touches = (int) $a['touches'];
        $boucliers = (int) $a['boucliers'];

        return " · {$touches} crâne".($touches > 1 ? 's' : '')
            ." / {$boucliers} bouclier".($boucliers > 1 ? 's' : '');
    }

    /**
     * Une frappe due APRÈS un défi du Chevalier non relevé (2026-10-16) se dit AVANT le coup :
     * sans cette phrase, la bête frappe sans qu'on sache pourquoi elle se retourne contre ce
     * héros-là. Le motif vient du serveur (`apres_defi`), jamais déduit ici.
     *
     * @param  array<string, mixed>  $a
     * @param  list<array{texte: string, ton: string}>  $lignes
     * @return list<array{texte: string, ton: string}>
     */
    private function enTeteDefi(array $a, array $lignes): array
    {
        $cible = (string) ($a['cible']['nom'] ?? 'un héros');

        $intro = match ($a['apres_defi'] ?? null) {
            'refuse' => "Le Chevalier refuse le défi : la bête se retourne contre {$cible}",
            'expire' => "Le temps du défi est écoulé : la bête se retourne contre {$cible}",
            'impossible' => "Aucune case pour relever le défi : la bête se retourne contre {$cible}",
            default => null,
        };

        return $intro === null ? $lignes : [$this->info($intro), ...$lignes];
    }

    /**
     * Attaque d'un monstre contre un héros (le héros ENCAISSE).
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function attaqueMonstre(array $a, bool $charge = false): array
    {
        // LE MÉTÉORE de Qwindrak : une attaque de figure qui n'est ni un coup de mêlée ni un tir — dite comme telle.
        if (! empty($a['meteore'])) {
            return $this->meteore($a);
        }

        $monstre = $a['monstre'] ?? 'Le monstre';
        $cible = $a['cible']['nom'] ?? 'un héros';
        $degats = (int) ($a['degats'] ?? 0);
        $des = $this->detailDes($a);
        $oracle = $this->suffixeOracle($a);
        // EN DIAGONALE (Assassin, « Each Assassin may attack diagonally », René 2026-11-06 : « J'ai été attaqué 2 fois…
        // est-ce que l'un des ennemis pouvait m'attaquer en diagonale ») : le contact est orthogonal partout ailleurs,
        // un coup venu du coin se DIT. `diagonale` est décidé par le moteur (`ResolveurTour::enDiagonale()`).
        $diag = ! empty($a['diagonale']) ? ' en diagonale' : '';

        // Un TIR se dit : « Gretzl » touchait Brokk à 12 cases sans que le fil dise que
        // la créature TIRAIT (partie du 2026-10-10) — or c'est toute la différence pour
        // l'archer, et pour le héros qui se demande pourquoi rien ne le protège. Le serveur
        // publie `portee` ; la charge, elle, n'est jamais un tir.
        $tire = ! $charge && self::estUnTir($a);

        // TOURELLE (Guardian Effigy, Dread Skull) : « fait feu » — une figure qui ne bouge pas, dite
        // comme telle, jamais un archer qui aurait pu s'approcher.
        $verbeTir = ! empty($a['tourelle']) ? 'fait feu sur' : 'tire sur';

        if ($degats <= 0) {
            // Même distinction côté monstre : un héros lisait « je pare »
            // quand la créature l'avait simplement manqué.
            return (int) ($a['touches'] ?? 0) === 0
                ? [['texte' => $charge
                    ? "{$monstre} charge {$cible} — et le manque{$des}{$oracle}"
                    : ($tire
                        ? "{$monstre} {$verbeTir} {$cible} — et le manque{$des}{$oracle}"
                        : "{$monstre} manque {$cible}{$diag}{$des}{$oracle}"), 'ton' => 'echec']]
                : [['texte' => $charge
                    ? "{$cible} encaisse la charge de {$monstre} sans dommage{$des}{$oracle}"
                    : ($tire
                        ? "{$cible} pare le tir de {$monstre}{$des}{$oracle}"
                        : "{$cible} pare l'assaut de {$monstre}{$diag}{$des}{$oracle}"), 'ton' => 'pare']];
        }

        $verbe = $charge ? "{$monstre} charge {$cible}" : ($tire ? "{$monstre} {$verbeTir} {$cible}" : "{$monstre} touche {$cible}{$diag}");
        $lignes = [['texte' => "{$verbe} (−{$degats} PV){$des}{$oracle}", 'ton' => 'subit']];

        // Ce que le coup a POSÉ sur le héros (venin, étreinte…) : dit dans l'ordre où
        // les choses arrivent, avant que le héros ne s'effondre le cas échéant.
        foreach ($this->lignesConditionsPosees($a, (string) $cible) as $ligne) {
            $lignes[] = $ligne;
        }

        if (! empty($a['cible_tombee'])) {
            $lignes[] = ['texte' => "{$cible} s'effondre !", 'ton' => 'chute'];
        }

        // Un ALLIÉ vaincu quitte la carte (2026-10-04) : sans cette ligne, sa
        // figurine disparaîtrait sans un mot.
        if (! empty($a['allie_vaincu'])) {
            $lignes[] = ['texte' => "{$cible} tombe et quitte le combat !", 'ton' => 'mort'];
        }

        // Fangwarden Armlet : l'allié appelé est tombé, la puissance s'endort.
        if (! empty($a['objet_dormant'])) {
            $d = (array) $a['objet_dormant'];
            $n = (int) ($d['quetes'] ?? 0);
            $lignes[] = ['texte' => "{$d['objet']} s'endort : il se réveillera après {$n} quête".($n > 1 ? 's' : '').' terminée'.($n > 1 ? 's' : ''), 'ton' => 'info'];
        }

        return $lignes;
    }

    /**
     * Attaque d'un héros contre un MEUBLE à PV/défense (2026-10-04) — Crystal
     * Cluster, Haut Autel, Coffre du Dread. Même détail de dés que
     * `attaqueOffensive()` (`detailDes()`), un ton distinct pour la
     * destruction d'un OBJET plutôt que la mort d'une créature.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function attaqueMobilier(array $a, string $acteurNom): array
    {
        $meuble = (string) ($a['mobilier'] ?? 'le meuble');
        $degats = (int) ($a['degats'] ?? 0);
        $des = $this->detailDes($a);

        if (! empty($a['detruit'])) {
            $lignes = [['texte' => "{$acteurNom} détruit {$meuble} !{$des}", 'ton' => 'mort']];

            // Élément-objectif : la chute GAGNE la quête — un effet automatique
            // qu'aucune ligne n'annoncerait serait muet (CLAUDE.md).
            if (! empty($a['objectif_detruit'])) {
                $lignes[] = ['texte' => "{$meuble} est détruit : les monstres qui restent quittent le jeu, la quête est gagnée !", 'ton' => 'succes'];
            }

            return $lignes;
        }

        if ($degats > 0) {
            return [['texte' => "{$acteurNom} ébrèche {$meuble} (−{$degats} PV){$des}", 'ton' => 'degats']];
        }

        // Même distinction que `attaqueOffensive()` : manqué ≠ paré.
        return (int) ($a['touches'] ?? 0) === 0
            ? [['texte' => "{$acteurNom} manque {$meuble}{$des}", 'ton' => 'echec']]
            : [['texte' => "{$meuble} résiste à l'assaut de {$acteurNom}{$des}", 'ton' => 'pare']];
    }

    /**
     * DANGERS MOBILES AUTONOMES (2026-10-23) — le rocher roulant et la brume de la mort jouent AU TOUR DU MJ, sans acteur :
     * chaque glissement, chaque passage et chaque destruction de la couche est une ligne du fil. Un effet automatique que
     * rien n'annonce est injouable (CLAUDE.md).
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function dangerMobile(array $a): array
    {
        $nom = (string) ($a['danger'] ?? 'Le danger');

        return match ($a['type']) {
            'danger_chute' => [$this->info("{$nom} tombe du plafond : {$a['heros']} vient de franchir la case déclencheur, le dernier de la troupe.")],
            'danger_roule' => $this->dangerRoule($a, $nom),
            'danger_avance' => $this->dangerAvance($a, $nom),
            'danger_detruit' => [['texte' => "{$a['heros']} détruit {$nom} ({$a['par']}).", 'ton' => 'succes']],
            'danger_sans_effet' => [['texte' => "{$a['heros']} frappe {$nom} avec {$a['arme']} — sans effet.", 'ton' => 'echec']],
            default => [],
        };
    }

    /** @param  array<string, mixed>  $a  @return list<array{texte: string, ton: string}> */
    private function dangerRoule(array $a, string $nom): array
    {
        $lignes = [$this->info("{$nom} roule de {$a['distance']} case(s)")];

        foreach ((array) ($a['touches'] ?? []) as $touche) {
            $lignes[] = $this->touchePassage($touche);
        }

        if (! empty($a['bloc'])) {
            $lignes[] = $this->info("{$nom} s'écrase au bout du couloir : le passage est bloqué pour le reste de la quête");
        }

        return $lignes;
    }

    /** @param  array<string, mixed>  $a  @return list<array{texte: string, ton: string}> */
    private function dangerAvance(array $a, string $nom): array
    {
        $lignes = [$this->info("{$nom} glisse de {$a['pas']} case(s)")];

        foreach ((array) ($a['touches'] ?? []) as $touche) {
            $lignes[] = $this->touchePassage($touche);
        }

        return $lignes;
    }

    /**
     * Un héros touché par un danger mobile. Dés de combat (rocher) : crânes comptés ; coup sec (brume) : les PV seuls.
     *
     * @param  array<string, mixed>  $t
     * @return array{texte: string, ton: string}
     */
    private function touchePassage(array $t): array
    {
        $perdus = (int) ($t['degats'] ?? 0);
        $faces = (array) ($t['faces'] ?? []);

        if ($faces === []) {
            return ['texte' => "{$t['heros']} est traversé : −{$perdus} PV", 'ton' => $perdus > 0 ? 'degats' : 'pare'];
        }

        $cranes = count(array_filter($faces, fn ($f) => $f === 'crane'));

        if ($perdus === 0) {
            return ['texte' => "{$t['heros']} évite le rocher : aucun crâne sur ".count($faces).' dés', 'ton' => 'pare'];
        }

        return ['texte' => "{$t['heros']} est écrasé : {$cranes} crâne(s) sur ".count($faces)." dés — −{$perdus} PV", 'ton' => 'degats'];
    }

    /**
     * Usage d'un objet qui n'est ni une attaque ni une potion (eau bénite,
     * chausse-trappes, bombe fumigène, Cor des Hearthkin) — TOMBAIT SUR
     * `default` jusqu'au lot First Light C : trouvé en câblant le Cor, dont
     * le silence aurait fait disparaître des squelettes de la carte sans un
     * mot. Couvre les quatre au passage, par la même règle.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function usageObjet(array $a, string $acteurNom): array
    {
        $nom = (string) ($a['objet'] ?? 'un objet');

        if (isset($a['squelettes_invoques'])) {
            return $this->corHearthkin($a, $acteurNom, $nom);
        }

        // FANGWARDEN ARMLET : l'allié appelé se DIT, avec son nom et sa case — il
        // apparaît sur la carte sans qu'aucun autre fil ne l'annonce.
        if (isset($a['allie']['nom'])) {
            return [[
                'texte' => "{$acteurNom} serre {$nom} : {$a['allie']['nom']} bondit à ses côtés",
                'ton' => 'tresor',
            ]];
        }

        // POTIONS DE DELTHRAK : ce que la potion a réellement fait (un effet
        // automatique que rien n'annonce est injouable).
        $effets = (array) ($a['potion']['effets'] ?? []);

        if (isset($effets['recupere'])) {
            $r = (array) $effets['recupere'];

            return [[
                'texte' => "{$acteurNom} boit {$nom} : ".($r['type'] === 'sort' ? 'le sort' : 'la compétence')." « {$r['nom']} » est de nouveau disponible",
                'ton' => 'succes',
            ]];
        }

        if (isset($effets['retire_condition'])) {
            return [[
                'texte' => "{$acteurNom} boit {$nom} : « {$effets['retire_condition']} » se dissipe",
                'ton' => 'succes',
            ]];
        }

        // POTION D'ALCHIMIE (Wizards of Morcar, carte de trésor) : « discard one
        // piece of equipment to gain 100 gold » — la pièce ET l'or se disent, et
        // « aucune pièce » se dit aussi : une potion qui ne rend rien sans le
        // dire serait un effet muet.
        if (array_key_exists('transmute', (array) ($a['potion']['effets'] ?? []))) {
            $transmute = (array) $a['potion']['effets']['transmute'];

            return [[
                'texte' => $transmute['piece'] !== null
                    ? "{$acteurNom} verse {$nom} sur « {$transmute['piece']} » : la pièce devient or — +{$transmute['or']} po pour le groupe"
                    : "{$acteurNom} verse {$nom} sur rien : aucune pièce d'équipement à transmuter",
                'ton' => $transmute['piece'] !== null ? 'tresor' : 'info',
            ]];
        }

        // Toute AUTRE potion : qui la boit, et ce qu'elle a fait (PV rendus, bonus de dés,
        // seconde attaque…). « X utilise Fiole de soin » sans cible ni PV rendus était un
        // effet muet (verdict Jungle 2026-10-10 §1).
        if (isset($a['potion']) && ($phrase = $this->potionBue($a['potion'], $acteurNom, $nom)) !== null) {
            return [$phrase];
        }

        if (! empty($a['tuee'])) {
            return [[
                'texte' => "{$acteurNom} verse {$nom} sur ".($a['cible']['nom'] ?? 'la créature').' — elle se dissout',
                'ton' => 'mort',
            ]];
        }

        if (isset($a['case'])) {
            return [['texte' => "{$acteurNom} pose {$nom}", 'ton' => 'info']];
        }

        if (! empty($a['enfume'])) {
            return [['texte' => "{$acteurNom} enfume ".($a['cible']['nom'] ?? 'un monstre')." avec {$nom}", 'ton' => 'info']];
        }

        return [['texte' => "{$acteurNom} utilise {$nom}", 'ton' => 'info']];
    }

    /**
     * Une potion bue : le buveur (qui n'est pas toujours le porteur) et chaque effet
     * que `MoteurPotions::boire()` a RÉELLEMENT produit. `null` si le moteur n'en a
     * publié aucun (l'appelant retombe alors sur « utilise »).
     *
     * @param  array<string, mixed>  $potion  résultat de `MoteurPotions::boire()`
     * @return array{texte: string, ton: string}|null
     */
    private function potionBue(array $potion, string $acteurNom, string $nom): ?array
    {
        $e = (array) ($potion['effets'] ?? []);
        $buveur = (string) ($potion['buveur'] ?? $acteurNom);
        $effets = [];

        if (isset($e['soin_pv_body'])) {
            $soin = (int) $e['soin_pv_body'];
            $effets[] = ($soin > 0 ? "+{$soin} PV de Body" : 'aucun PV de Body à rendre')
                .(isset($e['de']) ? ' (dé '.(int) $e['de'].')' : '');
        }

        if (isset($e['soin_pv_mind'])) {
            $effets[] = (int) $e['soin_pv_mind'] > 0 ? '+'.(int) $e['soin_pv_mind'].' PV de Mind' : 'aucun PV de Mind à rendre';
        }

        if (! empty($e['choc_leve'])) {
            $effets[] = 'le choc se lève';
        }

        if (isset($e['soin_source'])) {
            $effets[] = (int) ($e['soin_source']['rendus'] ?? 0) > 0
                ? '+'.(int) $e['soin_source']['rendus'].' PV de Body rendus'
                : 'rien à rendre';
        }

        if (isset($e['buff'])) {
            // La fiche d'objet dit aussi qui peut la recevoir et quelle condition elle pose : ici le
            // joueur vient de le faire, seul ce que le buff APPORTE (dés, durée) a sa place.
            $detail = array_values(array_filter(
                (array) ($e['buff_texte'] ?? []),
                fn ($l) => is_string($l) && ! str_starts_with($l, 'Cible') && ! str_starts_with($l, 'Applique'),
            ));
            $effets[] = "« {$e['buff']} »".($detail !== [] ? ' : '.implode(', ', $detail) : '');
        }

        if (! empty($e['attaque_supplementaire']) && ! isset($e['buff'])) {
            $effets[] = 'une seconde attaque ce tour';
        }

        if (isset($e['deplacement_restant'])) {
            $effets[] = 'déplacement porté à '.(int) $e['deplacement_restant'].' points';
        }

        if (isset($e['sorts_restaures'])) {
            $n = count((array) $e['sorts_restaures']);
            $effets[] = $n > 0 ? "{$n} sort".($n > 1 ? 's' : '').' de nouveau disponible'.($n > 1 ? 's' : '') : 'aucun sort à rendre';
        }

        if (isset($e['rabais_recrutement'])) {
            $effets[] = 'recrutements à −'.(int) $e['rabais_recrutement']['po'].' po ('.(int) $e['rabais_recrutement']['restants'].' restants)';
        }

        if ($effets === []) {
            return null;
        }

        $porteur = (string) ($potion['porteur'] ?? $acteurNom);
        $debut = $buveur !== $porteur ? "{$porteur} tend {$nom} à {$buveur}" : "{$buveur} boit {$nom}";
        $pv = isset($e['soin_pv_body'], $potion['pv_body'], $potion['pv_body_max'])
            ? ' — '.$buveur.' est à '.(int) $potion['pv_body'].'/'.(int) $potion['pv_body_max'].' PV'
            : '';

        return ['texte' => "{$debut} : ".implode(' ; ', $effets).$pv, 'ton' => 'succes'];
    }

    /**
     * COR DES HEARTHKIN (First Light, FL-Q p. 6) : nomme chaque héros servi,
     * et dit que le cor est détruit — « the horn crumbles to dust ».
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function corHearthkin(array $a, string $acteurNom, string $nom): array
    {
        $noms = collect((array) ($a['squelettes_invoques'] ?? []))
            ->pluck('personnage')->filter()->implode(', ');

        return [[
            'texte' => "{$acteurNom} souffle dans {$nom} : un Squelette Hearthkin se dresse pour chaque héros"
                .($noms !== '' ? " ({$noms})" : '').' — le cor tombe en poussière',
            'ton' => 'tresor',
        ]];
    }

    /**
     * Draconic Flight (First Light, carte Dragon) : le COUP du vol, joué au
     * contact de sa proie après la jambe 1 (le trajet lui-même est rendu par
     * `deplacementMonstre()`, « prend son vol »). Pas de `cible` = rien à
     * frapper : ligne de repli, puisque `MoteurDread::tourDraconique()` ne
     * publie un coup qu'avec une cible. Voir `docs/contrat-api.md` (First Light).
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function volDraconique(array $a): array
    {
        $monstre = $a['monstre'] ?? 'Le monstre';

        if (! isset($a['cible'])) {
            return [$this->info("{$monstre} fond en vol et se rapproche")];
        }

        $cible = $a['cible']['nom'] ?? 'un héros';
        $degats = (int) ($a['degats'] ?? 0);
        $des = $this->detailDes($a);
        $intro = "{$monstre} fond sur {$cible}";

        if ($degats <= 0) {
            return (int) ($a['touches'] ?? 0) === 0
                ? [['texte' => "{$intro} — et la manque{$des}", 'ton' => 'echec']]
                : [['texte' => "{$cible} pare l'assaut du {$monstre}{$des}", 'ton' => 'pare']];
        }

        $lignes = [['texte' => "{$intro} (−{$degats} PV){$des}", 'ton' => 'subit']];
        if (! empty($a['cible_tombee'])) {
            $lignes[] = ['texte' => "{$cible} s'effondre !", 'ton' => 'chute'];
        }

        return $lignes;
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function sort(array $a, string $acteurNom): array
    {
        // UN PARCHEMIN LU PAR UN HÉROS QUI NE LANCE PAS DE SORTS (René, 2026-11-06 : « le nain a utilisé le parchemin
        // et rien ne dit si ça a fonctionné ») : son jet de Mind décide (`ResolveurTour::resoudreParchemin()`, `jet`,
        // `gaspille`). Raté, le fil écrivait quand même « lance Luciole », et la table « Luciole opère ».
        $jetParchemin = ($a['type'] ?? null) === 'parchemin' && is_array($a['jet'] ?? null)
            ? $this->desJetUnilateral($a['jet'], $acteurNom)
            : null;

        if (($a['type'] ?? null) === 'parchemin' && ! empty($a['gaspille'])) {
            return [array_filter([
                'texte' => "{$acteurNom} tente de lire ".($a['sort']['nom'] ?? 'un parchemin').' — jet de Mind raté : le parchemin est perdu',
                'ton' => 'echec',
                'des' => $jetParchemin,
            ], fn ($v) => $v !== null)];
        }

        $lignes = $this->lignesSort($a, $acteurNom);

        if ($jetParchemin !== null) {
            array_unshift($lignes, [
                'texte' => "{$acteurNom} déchiffre le parchemin (jet de Mind réussi)",
                'ton' => 'succes',
                'des' => $jetParchemin,
            ]);
        }

        // Un sort ÉPARGNÉ (Anneau de sort) restait allumé sur la manette sans
        // que le fil dise pourquoi : un effet automatique que rien n'annonce
        // est injouable (2026-09-25).
        //
        // ⚠ `sort_preserve === 'talent'` (garde_sort_qui_tue — Chant runique,
        // Appel de la forêt) N'EST PLUS dit ici depuis que ce même message
        // part comme popup `ton: talent` (`ResolveurTour::preserverSort()` →
        // `AnnoncesTalents`) : les deux auraient annoncé deux fois la même
        // chose. L'Anneau de sort n'est pas un talent, sa ligne reste seule ici.
        if (! empty($a['sort_preserve']) && $a['sort_preserve'] !== 'talent') {
            $par = $a['sort_preserve_par'] ?? ($a['sort_preserve'] === 'anneau_de_sort' ? 'l\'Anneau de sort' : null);
            $lignes[] = $this->info(($a['sort']['nom'] ?? 'Le sort').' reste disponible'.($par !== null ? " ({$par})" : ''));
        }

        return $lignes;
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function lignesSort(array $a, string $acteurNom): array
    {
        // LE MJ A RÉAGI AU SORT (René, 2026-10-15) : annulé, renvoyé, dissipé en vain ou
        // défait après coup. Une seule porte pour les quatre — `reactions_mj` est publié
        // par `ResolveurTour::sousReactionMj()`, jamais recomposé ici.
        if (is_array($a['reactions_mj'] ?? null) && $a['reactions_mj'] !== []) {
            return $this->lignesSortAvecReactionsMj($a, $acteurNom);
        }

        // ZONE DE DÉGÂTS D'UN HÉROS (Morsure du Froid, 2026-11-13) : une ligne par figure, décidée par la résolution
        // (`ResolveurTour::sortDeZoneDegats()`). Le repli « lance X sur Y » n'a pas de cible unique à nommer ici.
        if (is_array($a['resultats'] ?? null) && is_string($a['zone'] ?? null)) {
            return $this->lignesSortDeZone($a, $acteurNom);
        }

        $nom = $a['sort']['nom'] ?? 'un sort';
        $cible = $a['cible']['nom'] ?? null;
        $des = $this->detailDes($a);

        // CLAIRVOYANCE et UNLEARN (Wizards of Morcar, 2026-10-08) : pas de dé ni
        // de cible à lire — le résultat est DÉCIDÉ par le moteur et publié dans
        // `texte`. Sans cette branche le fil ne disait que « X lance Clairvoyance » :
        // ni la vision ni l'oubli n'arrivaient au journal, ni sur les manettes.
        if (in_array($a['mode'] ?? null, ['vision_salle', 'oubli_sort', 'pose_ombre'], true) && ($a['texte'] ?? '') !== '') {
            return [['texte' => "{$acteurNom} lance {$nom} — {$a['texte']}", 'ton' => 'info']];
        }

        if (! empty($a['cible_vaincue'])) {
            return [['texte' => "{$acteurNom} foudroie {$cible} d'un {$nom} !{$des}", 'ton' => 'mort']];
        }

        // ÉTAT DE CHOC LEVÉ (René, 2026-10-01) : Récupération Psychique (et
        // tout futur sort qui restaure le Mind) peut sortir un allié du choc —
        // « if the creature later restores Mind Points, they are no longer in
        // shock ». Un effet automatique que rien n'annonce est injouable.
        if (! empty($a['choc_leve']) && $cible !== null) {
            return [['texte' => "{$acteurNom} lance {$nom} sur {$cible} — l'état de choc se lève", 'ton' => 'succes']];
        }

        $degats = (int) ($a['degats'] ?? 0);
        if ($degats > 0 && $cible !== null) {
            return [['texte' => "{$acteurNom} lance {$nom} sur {$cible} (−{$degats} PV){$des}", 'ton' => 'degats']];
        }

        // SORTS SANS DÉGÂT (verdict Morcar 2026-10-09 §1) : soins, soutiens,
        // contrôle, murs. Ils retombaient sur « X lance Y sur Z » — qui ne dit pas
        // CE QUI a changé, donc indiscernable d'un sort sans effet.
        $effet = $this->effetDeSortSansDegat($a, $acteurNom, (string) $nom, $cible);

        if ($effet !== null) {
            return $effet;
        }

        // Un sort de DÉGÂTS qui n'en fait aucun a été PARÉ : il faut le dire, et
        // montrer les dés. La ligne se contentait de « Aldric lance Trait de Feu
        // sur X » — indiscernable d'un sort utilitaire, et le joueur ne pouvait
        // pas savoir s'il avait raté, été paré, ou rien fait du tout. Constaté
        // en test de jeu (2026-08-10) : deux Boules de Feu sur un troll, aucune
        // trace de ce qui s'était passé, là où l'attaque du monstre affichait
        // « (−2 PV) · 3 crânes / 1 bouclier ».
        if ($cible !== null && isset($a['faces_attaque'])) {
            return [['texte' => "{$cible} encaisse le {$nom} d'{$acteurNom} sans dommage{$des}", 'ton' => 'pare']];
        }

        $suffixe = $cible !== null ? " sur {$cible}" : '';

        return [['texte' => "{$acteurNom} lance {$nom}{$suffixe}{$des}", 'ton' => 'info']];
    }

    /**
     * Le fil d'une ZONE DE DÉGÂTS d'un héros : une ligne d'en-tête (le nombre de figures de la zone), puis UNE ligne par
     * figure — ce qu'elle a encaissé, ce qui l'a protégée, ce qui a réduit le coup. Les tons sont décidés par le résultat
     * (degats, mort, chute, pare), jamais par le nom du sort.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function lignesSortDeZone(array $a, string $acteurNom): array
    {
        $nom = (string) ($a['sort']['nom'] ?? 'un sort');
        $resultats = array_values(array_filter((array) $a['resultats'], 'is_array'));

        $lignes = [$this->info("{$acteurNom} lance {$nom} — ".count($resultats).' figure'.(count($resultats) > 1 ? 's' : '').' dans sa zone')];

        foreach ($resultats as $resultat) {
            $cible = (string) ($resultat['cible']['nom'] ?? 'une figure');
            $degats = (int) ($resultat['degats'] ?? 0);
            $heros = ($resultat['cible']['type'] ?? null) === 'heros';

            if (! empty($resultat['absorbe'])) {
                $lignes[] = ['texte' => "{$cible} est protégé : {$nom} ne l'atteint pas", 'ton' => 'pare'];
            } elseif (! empty($resultat['cible_vaincue'])) {
                $lignes[] = $heros
                    ? ['texte' => "{$cible} s'effondre (−{$degats} PV) !", 'ton' => 'chute']
                    : ['texte' => "{$cible} tombe (−{$degats} PV) !", 'ton' => 'mort'];
            } elseif ($degats > 0) {
                $lignes[] = ['texte' => "{$cible} subit −{$degats} PV", 'ton' => 'degats'];
            } else {
                $lignes[] = ['texte' => "{$cible} encaisse {$nom} sans dommage", 'ton' => 'pare'];
            }

            // BRASSARD DE GLACE et réductions de talent : le coup réduit se DIT, nommé par ce qui le réduit. Un bonus de
            // dégâts (Puissance brute du magicien) s'annonce à l'inverse : le signe de la valeur décide du verbe.
            foreach ((array) ($resultat['modificateurs'] ?? []) as $modificateur) {
                $valeur = (int) $modificateur['valeur'];

                $lignes[] = $valeur < 0
                    ? ['texte' => "{$cible} : {$modificateur['source']} réduit le coup de ".abs($valeur), 'ton' => 'pare']
                    : ['texte' => "{$cible} : {$modificateur['source']} ajoute {$valeur} au coup", 'ton' => 'succes'];
            }
        }

        return $lignes;
    }

    /**
     * Le fil d'un sort que le MJ a rencontré : annulé (`sort_annule`), renvoyé
     * (`sort_renvoye`), dissipé en vain, ou défait après coup (*Break*).
     *
     * Le héros a LANCÉ son sort dans les quatre cas — c'est la première ligne quand rien
     * n'a eu lieu —, puis la réaction, puis (renvoi) ce que le sort fait à son lanceur.
     * Une tentative de dissipation ratée précède l'effet normal, *Break* le suit.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function lignesSortAvecReactionsMj(array $a, string $acteurNom): array
    {
        $reactions = array_values(array_filter((array) $a['reactions_mj'], 'is_array'));
        $nom = (string) ($a['sort']['nom'] ?? 'un sort');
        $sansReactions = array_diff_key($a, ['reactions_mj' => true]);

        if (! empty($a['sort_annule'])) {
            $visee = $a['cible']['nom'] ?? null;
            $lignes = [$this->info("{$acteurNom} lance {$nom}".($visee !== null ? " sur {$visee}" : ''))];

            foreach ($reactions as $reaction) {
                $lignes[] = $this->ligneReactionMj($reaction, $acteurNom, $nom);
            }

            return $lignes;
        }

        if (! empty($a['sort_renvoye'])) {
            $par = (string) ($reactions[0]['par']['nom'] ?? 'le maître du jeu');
            $lignes = [$this->info("{$acteurNom} lance {$nom} sur {$par}")];

            foreach ($reactions as $reaction) {
                $lignes[] = $this->ligneReactionMj($reaction, $acteurNom, $nom);
            }

            return [...$lignes, ...$this->lignesRenvoi($a, $acteurNom, $nom)];
        }

        $avant = [];
        $apres = [];

        foreach ($reactions as $reaction) {
            if (($reaction['issue'] ?? null) === ReactionsMj::ISSUE_ROMPU) {
                $apres[] = $this->ligneReactionMj($reaction, $acteurNom, $nom);
            } else {
                $avant[] = $this->ligneReactionMj($reaction, $acteurNom, $nom);
            }
        }

        return [...$avant, ...$this->lignesSort($sansReactions, $acteurNom), ...$apres];
    }

    /**
     * La ligne d'une réaction du MJ, pour la scène de table : même phrase que le fil, un
     * seul corps (`ligneReactionMj()`).
     *
     * @param  array<string, mixed>  $r
     * @return array{texte: string, ton: string}
     */
    public function ligneReactionMjPublique(array $r, string $acteurNom, string $nomSort): array
    {
        return $this->ligneReactionMj($r, $acteurNom, $nomSort);
    }

    /**
     * UNE réaction du MJ, en une ligne : qui, avec quoi, et ce que ça change. Les dés de la
     * *Dispel* y sont toujours — c'est le seul jet que le héros ne lance pas lui-même.
     *
     * @param  array<string, mixed>  $r
     * @return array{texte: string, ton: string}
     */
    private function ligneReactionMj(array $r, string $acteurNom, string $nomSort): array
    {
        $par = (string) ($r['par']['nom'] ?? 'Le maître du jeu');
        $carte = (string) ($r['carte'] ?? 'Réaction');

        return match ($r['mecanique'] ?? null) {
            MotsClesReactionMj::ANNULE_SORT_CIBLANT => [
                'texte' => "{$par} annule {$nomSort} — une capacité à usage unique vient de jouer",
                'ton' => 'echec',
            ],
            // *Consume Magic* (Magrian, F6646 p. 33) : le sort est annulé, et la figure regagne 2 PV de Body (plafonnés).
            MotsClesReactionMj::CONSOMME_MAGIE => [
                'texte' => "{$par} annule {$nomSort} — une capacité à usage unique vient de jouer".(
                    (int) ($r['soin'] ?? 0) > 0
                        ? " : il regagne {$r['soin']} PV de Corps"
                        : ' : il est déjà à son maximum de Corps'
                ),
                'ton' => 'echec',
            ],
            MotsClesReactionMj::ROMPT_SORT_ACTIF => [
                'texte' => "{$par} met fin au sort : ".implode(', ', array_map(
                    fn ($c) => (string) ($c['libelle'] ?? $c['cle'] ?? 'un état'),
                    (array) ($r['conditions_levees'] ?? []),
                ))." — une capacité à usage unique vient de jouer",
                'ton' => 'echec',
            ],
            'renvoie' => [
                'texte' => "{$par} — {$carte} (sans action) : {$nomSort} est renvoyé sur son lanceur !",
                'ton' => 'echec',
            ],
            default => $this->ligneDissipation($r, $par, $carte, $nomSort),
        };
    }

    /**
     * *Dispel* : « Mind + 1 dé rouge » de chaque côté, le plus haut total annule. Les deux
     * totaux sont dits — l'égalité, perdue pour le MJ, y reste lisible.
     *
     * @param  array<string, mixed>  $r
     * @return array{texte: string, ton: string}
     */
    private function ligneDissipation(array $r, string $par, string $carte, string $nomSort): array
    {
        $jet = (array) ($r['jet'] ?? []);
        $mj = (array) ($jet['lanceur'] ?? []);
        $heros = (array) ($jet['heros'] ?? []);
        $annule = ($r['issue'] ?? null) === ReactionsMj::ISSUE_ANNULE;

        $de = fn (array $c) => 'Mind '.(int) ($c['mind'] ?? 0).' + dé '.(int) ($c['de'] ?? 0).' = '.(int) ($c['total'] ?? 0);

        return [
            'texte' => "{$par} — {$carte} (sans action) : ".$de($mj).' contre '.$de($heros)
                .($annule ? " — {$nomSort} est annulé" : ' — le sort tient'),
            'ton' => $annule ? 'echec' : 'succes',
        ];
    }

    /**
     * Ce que le sort renvoyé fait à son LANCEUR (*Mirror Magic*) : « The hero then suffers
     * the effect of the spell ». Les mêmes issues que le tir sur un compagnon, dites pour
     * celui qui les subit de sa propre main — « Aldric lance Boule de Feu sur Aldric »
     * ne dirait pas ce qui vient de se passer.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function lignesRenvoi(array $a, string $heros, string $nom): array
    {
        if (! empty($a['immunite_degat'])) {
            return [['texte' => "{$heros} est protégé contre son propre {$nom}", 'ton' => 'pare']];
        }

        $degats = (int) ($a['degats'] ?? 0);

        if ($degats > 0) {
            $lignes = [['texte' => "{$heros} subit son propre {$nom} (−{$degats} PV)", 'ton' => 'subit']];

            if (! empty($a['cible_tombee'])) {
                $lignes[] = ['texte' => "{$heros} s'effondre sous son propre sort", 'ton' => 'chute'];
            }

            return $lignes;
        }

        if (array_key_exists('effet_applique', $a)) {
            return [empty($a['effet_applique'])
                ? ['texte' => "{$heros} résiste à son propre {$nom}", 'ton' => 'pare']
                : ['texte' => "{$heros} subit son propre {$nom} — ".($a['condition'] ?? 'affecté'), 'ton' => 'subit']];
        }

        if (isset($a['mode']) || isset($a['texte'])) {
            return [$this->info("{$heros} subit son propre {$nom} — ".($a['texte'] ?? 'sans autre effet'))];
        }

        return [['texte' => "{$heros} encaisse son propre {$nom} sans dommage", 'ton' => 'pare']];
    }

    /**
     * L'EFFET d'un sort qui ne blesse pas, dit pour ce qu'il a RÉELLEMENT produit.
     *
     * `null` quand le payload ne porte aucune des formes connues : l'appelant
     * retombe alors sur « X lance Y ».
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>|null
     */
    private function effetDeSortSansDegat(array $a, string $acteurNom, string $nom, ?string $cible): ?array
    {
        $mode = $a['mode'] ?? null;

        // ÉCLAIR (rayon de sort) : une ligne par figure sur la ligne — traversée, abattue ou, pour une
        // créature « immune to all spell effects » (Guardian Effigy), IMMUNISÉE : le rayon passe sans
        // l'atteindre. Le payload de sort ne portait cette liste que pour personne.
        if (! empty($a['rayon']) && is_array($a['touches'] ?? null)) {
            $lignes = [$this->info("{$acteurNom} lance {$nom}")];

            foreach ($a['touches'] as $t) {
                $nomFigure = (string) ($t['nom'] ?? 'Une figure');
                $lignes[] = match (true) {
                    ! empty($t['immunise']) => ['texte' => "{$nomFigure} est immunisé contre {$nom} — le rayon passe sans l'atteindre", 'ton' => 'pare'],
                    ! empty($t['vaincu']) => ['texte' => "{$nomFigure} est foudroyé !", 'ton' => 'mort'],
                    ($t['type'] ?? null) === 'heros' => ['texte' => "{$nomFigure} est pris dans le rayon (−".(int) ($t['degats'] ?? 0).' PV)', 'ton' => 'subit'],
                    default => ['texte' => "{$nomFigure} est traversé (−".(int) ($t['degats'] ?? 0).' PV)', 'ton' => 'degats'],
                };
            }

            return $lignes;
        }

        // Murs et portes : une POSE, pas une victime.
        if ($mode === 'pose_mur_magique') {
            return [$this->info("{$acteurNom} lance {$nom} — ".mb_strtolower((string) ($a['mobilier']['nom'] ?? 'un mur magique')).' se dresse sur deux cases')];
        }

        // Pont de Glace (*Ice Bridge*, lot 4, 2026-11-13) : une POSE décidée, dite au fil. Le verbe suit le support — un parchemin
        // se LIT, un sort se lance — et l'élément couvert est nommé comme le menu le nomme (« la Fosse », « la Rivière gelée »).
        if ($mode === 'pose_pont') {
            $verbe = ($a['type'] ?? null) === 'parchemin' ? 'lit' : 'lance';
            $couvert = (string) ($a['element']['nom'] ?? 'un piège');
            $repere = isset($a['cases'][0]) ? " en {$a['cases'][0]['x']},{$a['cases'][0]['y']}" : '';

            // Pas d'article devant le nom : « Fosse », « Rivière gelée », « Sol meuble » n'ont pas le même genre.
            return [['texte' => "{$acteurNom} {$verbe} {$nom} : un pont de glace est posé — {$couvert}{$repere}", 'ton' => 'info']];
        }

        if ($mode === 'ouvre_porte') {
            return [$this->info("{$acteurNom} lance {$nom} — une porte s'ouvre à distance")];
        }

        // Soin de ZONE (Chant de guérison) : une ligne par héros réellement soigné.
        if (isset($a['soignes'])) {
            $soignes = (array) $a['soignes'];

            if ($soignes === []) {
                return [$this->info("{$acteurNom} lance {$nom} — personne n'avait de blessure à soigner")];
            }

            $lignes = [['texte' => "{$acteurNom} lance {$nom} : ".count($soignes).' héros soigné'.(count($soignes) > 1 ? 's' : ''), 'ton' => 'succes']];

            foreach ($soignes as $s) {
                $lignes[] = ['texte' => ((string) ($s['nom'] ?? 'Un héros')).' récupère '.(int) ($s['soin'] ?? 0).' PV de Body'
                    .(! empty($s['releve']) ? ' et se relève' : ''), 'ton' => 'succes'];
            }

            return $lignes;
        }

        // FLAMME DE ZARGON (lot E2, G0052 q. 13) : l'Eau de Guérison jetée sur une figure flambante — le dé se dit à part
        // (`flamme_de_zargon`).
        if (! empty($a['flamme']) && $cible !== null) {
            return [['texte' => "{$acteurNom} lance {$nom} sur {$cible} : la flamme vacille", 'ton' => 'info']];
        }

        // Soin du Corps (Eau de Guérison…).
        if (array_key_exists('soin', $a) && $cible !== null) {
            $rendus = (int) $a['soin'];

            return [[
                'texte' => $rendus > 0
                    ? "{$acteurNom} lance {$nom} sur {$cible} : +{$rendus} PV de Body".(isset($a['pv_body_apres']) ? ' ('.(int) $a['pv_body_apres'].' PV)' : '').(! empty($a['releve']) ? ' — il se relève' : '')
                    : "{$acteurNom} lance {$nom} sur {$cible} — déjà en pleine forme, rien à soigner",
                'ton' => $rendus > 0 ? 'succes' : 'info',
            ]];
        }

        // Récupération psychique : le Mind remonte.
        if (array_key_exists('soin_pv_mind', $a) && $cible !== null) {
            return [['texte' => "{$acteurNom} lance {$nom} sur {$cible} : +".(int) $a['soin_pv_mind'].' point(s) de Mind', 'ton' => 'succes']];
        }

        if (! empty($a['tour_supplementaire']) && $cible !== null) {
            return [['texte' => "{$acteurNom} lance {$nom} : {$cible} jouera un tour supplémentaire", 'ton' => 'succes']];
        }

        // Sort mental (Sommeil, Terreur, Tempête…) : ce que la cible a VRAIMENT subi.
        if ($cible !== null && (array_key_exists('mind_cible', $a) || array_key_exists('effet_applique', $a))) {
            return [$this->effetMental($a, $acteurNom, $nom, $cible)];
        }

        // Sort mental de ZONE (Flamme hypnotique) : une liste de figures prises.
        if (! empty($a['zone']) && is_array($a['touches'] ?? null)) {
            // IMMUNISÉS (`MotsClesAdversaires`) : une créature « immune to all spell effects » — ou à
            // la condition de ce sort — n'est pas « prise dans le sort », et le fil le DIT.
            $pris = array_filter($a['touches'], fn ($t) => empty($t['immunise']));
            $immunises = array_filter($a['touches'], fn ($t) => ! empty($t['immunise']));
            $noms = array_map(fn ($t) => (string) ($t['nom'] ?? 'une figure'), array_values($pris));

            $lignes = [$noms === []
                ? $this->info("{$acteurNom} lance {$nom} — personne n'est affecté")
                : ['texte' => "{$acteurNom} lance {$nom} : ".implode(', ', $noms).' '.(count($noms) > 1 ? 'sont pris' : 'est pris').' dans le sort', 'ton' => 'succes']];

            foreach ($immunises as $t) {
                $lignes[] = ['texte' => ((string) ($t['nom'] ?? 'Une créature'))." est immunisé contre {$nom} — le sort passe sans l'atteindre", 'ton' => 'pare'];
            }

            return $lignes;
        }

        // Soutien (Courage, Voile de Brume, Traverser la Pierre…) : la condition posée.
        if (isset($a['condition'], $a['source']) && $cible !== null) {
            $duree = ($a['duree_texte'] ?? null) !== null ? ', '.$a['duree_texte'] : '';

            return [['texte' => $cible === $acteurNom
                ? "{$acteurNom} lance {$nom} — {$a['condition']}{$duree}"
                : "{$acteurNom} lance {$nom} sur {$cible} — {$a['condition']}{$duree}", 'ton' => 'succes']];
        }

        return null;
    }

    /**
     * Un sort MENTAL de héros sur sa cible, dit pour ce qu'il a produit — pas pour
     * ce que le sort cherchait à produire.
     *
     * ⚠ Sommeil : « effet_applique: true + condition: Endormi + rupture_immediate:
     * true » (verdict Morcar 2026-10-09 §2) racontait un monstre endormi qui ne
     * l'était pas. Le payload dit maintenant `effet_applique: false` quand la
     * rupture a eu lieu sur-le-champ, et cette phrase le raconte : endormi… puis
     * réveillé aussitôt.
     *
     * @param  array<string, mixed>  $a
     * @return array{texte: string, ton: string}
     */
    private function effetMental(array $a, string $acteurNom, string $nom, string $cible): array
    {
        $condition = (string) ($a['condition'] ?? 'affecté');
        $des = empty($a['des_rupture']) ? '' : ' · dés de rupture '.implode(', ', (array) $a['des_rupture']);

        if (($a['issue'] ?? null) === 'immunise') {
            return ['texte' => "{$cible} est immunisé contre {$nom} (aucun esprit à atteindre)", 'ton' => 'pare'];
        }

        if (empty($a['effet_applique'])) {
            // Défait par le MJ (*Break*) : le sort a PRIS, la réaction suit sur sa propre ligne.
            if (! empty($a['rompu_par_mj'])) {
                return ['texte' => "{$cible} subit {$nom} ({$condition})…", 'ton' => 'succes'];
            }

            // Rompu à l'instant : le sort a PRIS, puis cédé.
            if (! empty($a['rupture_immediate'])) {
                return ['texte' => "{$cible} subit {$nom} ({$condition})… puis s'en libère aussitôt{$des}", 'ton' => 'echec'];
            }

            return ['texte' => ! empty($a['sans_jet'])
                ? "{$nom} ne peut rien contre {$cible} (Mind hors de portée du sort)"
                : "{$cible} résiste à {$nom}", 'ton' => 'pare'];
        }

        return ['texte' => $condition === 'Endormi'
            ? "{$cible} s'endort sous {$nom}{$des}"
            : "{$cible} subit {$nom} — {$condition}{$des}", 'ton' => 'succes'];
    }

    /**
     * *Esprit Ardent* : un rayon qui traverse. Une ligne par ennemi brûlé, plus
     * l'annonce — sans quoi trois monstres perdraient des PV sans explication.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    /**
     * Le sort de Dread du porteur (Talisman du Savoir maudit, 2026-10-29) : une ligne d'en-tête, une par figure touchée
     * (ou immunisée), puis le gain de Mind du lancer.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function sortDreadPorteur(array $a, string $acteurNom): array
    {
        $lignes = [$this->info("{$acteurNom} lance {$a['sort']}, un sort du maître du donjon porté par son talisman")];

        foreach ((array) ($a['touches'] ?? []) as $touche) {
            if (! empty($touche['immunise'])) {
                $lignes[] = $this->info("{$touche['nom']} est immunisé aux sorts : rien ne le touche");

                continue;
            }

            $lignes[] = [
                'texte' => empty($touche['vaincu'])
                    ? "{$touche['nom']} perd {$touche['degats']} PV de Body"
                    : "{$touche['nom']} tombe sous le sort !",
                'ton' => empty($touche['vaincu']) ? 'degats' : 'mort',
            ];
        }

        if ((int) ($a['mind_gagne'] ?? 0) > 0) {
            $lignes[] = $this->info("{$acteurNom} gagne {$a['mind_gagne']} PV de Mind à ce lancer");
        }

        return $lignes;
    }

    private function rayon(array $a, string $acteurNom): array
    {
        $lignes = [$this->info("{$acteurNom} projette ".($a['technique'] ?? 'un rayon'))];

        foreach ((array) ($a['touches'] ?? []) as $touche) {
            $lignes[] = [
                'texte' => empty($touche['vaincu'])
                    ? "{$touche['nom']} est traversé (−{$touche['degats']} PV)"
                    : "{$touche['nom']} est réduit en cendres !",
                'ton' => empty($touche['vaincu']) ? 'degats' : 'mort',
            ];
        }

        return $lignes;
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function jet(array $a, string $acteurNom): array
    {
        // Fouille de zone : restitue ce qui a été révélé (auparavant muet).
        if (($a['option_id'] ?? null) === 'fouiller') {
            // ÉCHEC : le jet a raté, donc RIEN n'est établi — la zone peut encore cacher des
            // pièges ou des passages. ≠ réussite sans trouvaille (ci-dessous), qui dit que la
            // zone est SÛRE (verdict Jungle 2026-10-10 §3 : « rien » / « rien de suspect »
            // se lisaient pareil alors que leur sens est opposé).
            // NOTE DE QUÊTE (lot K5g) : la salle a répondu par une note, annoncée effet par effet (`note_de_quete`) —
            // surtout pas « aucun piège ni passage » : c'est la note qui dit ce qu'on trouve.
            // COFFRE PIÉGÉ de l'auteur trouvé (mode classique, lot E1) : il se désamorce ensuite, le dire.
            $coffre = is_array($a['coffre_piege_trouve'] ?? null)
                ? [['texte' => "{$acteurNom} découvre un piège sur le coffre : ".($a['coffre_piege_trouve']['nom'] ?? 'piège de coffre').' — à désamorcer avant de fouiller le trésor', 'ton' => 'succes']]
                : [];
            if (($a['issue'] ?? null) === 'note') {
                return [['texte' => "{$acteurNom} fouille la zone…", 'ton' => 'info'], ...$coffre];
            }
            if (! self::jetReussi($a)) {
                return [['texte' => "{$acteurNom} fouille la zone : jet raté — rien n'est révélé (la zone peut encore cacher des pièges ou des passages)", 'ton' => 'echec']];
            }
            $pieges = count($a['pieges_reveles'] ?? []);
            $portes = count($a['portes_revelees'] ?? []);
            $trouve = array_filter([
                $pieges > 0 ? "{$pieges} piège".($pieges > 1 ? 's' : '') : null,
                $portes > 0 ? "{$portes} passage".($portes > 1 ? 's' : '') : null,
            ]);
            if ($coffre !== [] && $trouve === []) {
                return $coffre;
            }

            return [...$coffre, [
                'texte' => $trouve === []
                    ? "{$acteurNom} fouille la zone : bien cherché — aucun piège ni passage secret ici"
                    : "{$acteurNom} fouille : ".implode(' et ', $trouve).' !',
                'ton' => 'succes',
            ]];
        }

        // Épreuve : le jet ne disait que « réussi ». Ce qu'elle avait DONNÉ
        // vivait dans le payload et n'était rendu nulle part — deux « Dalle
        // descellée » réussies ont versé 100 pièces chacune en silence, et une
        // « Inscription menaçante » n'avait rien à dissiper sans le dire
        // (partie du 2026-09-04). Même classe de défaut que les sorts de Dread.
        if (isset($a['epreuve'])) {
            return $this->epreuve($a, $acteurNom);
        }

        $libelle = $a['libelle'] ?? 'un jet';
        $reussi = self::jetReussi($a);

        $lignes = [[
            'texte' => "{$acteurNom} — {$libelle} : ".($reussi ? 'réussi' : 'échoué'),
            'ton' => $reussi ? 'succes' : 'echec',
        ]];

        // FRACASSER UN MEUBLE (lot E4, remarque 4) : l'effet sur la pièce est la décision du résolveur (`detruit`) — un
        // quasi-échec ne fracasse rien, et le fil ne le laisse pas deviner. Le butin d'une pièce fouillable détruite (la
        // dernière fouille rendue au destructeur, `butin`) se lit comme une fouille : même formateur.
        if (isset($a['mobilier'])) {
            if (! empty($a['detruit'])) {
                $lignes[] = ['texte' => self::leMeuble((string) $a['mobilier']).' vole en morceaux : le passage est libre', 'ton' => 'succes'];
            }

            if (isset($a['butin'])) {
                $lignes = [...$lignes, ...$this->fouille((array) $a['butin'], $acteurNom)];
            }
        }

        return $lignes;
    }

    /**
     * Pourquoi le monstre errant tiré n'a pas surgi (lot E4, remarque 7, 2026-11-29). La RAISON est décidée par le résolveur
     * (`errant_raison` : `figure_absente`, `bestiaire`, `pas_de_case`) ; le fil la dit, sans quoi le joueur n'entend qu'un
     * bruit qui ne mène à rien. Une phrase, sujet « un monstre errant » — partagée par la fouille et par la note « errants ».
     */
    public static function errantNonPlace(string $raison): string
    {
        return match ($raison) {
            'figure_absente' => "la carte fait jouer une figure posée, mais aucune n'est encore en jeu : rien ne se passe",
            'bestiaire' => "un monstre errant aurait surgi, mais la quête n'en a plus à lâcher",
            'pas_de_case' => "un monstre errant aurait surgi, mais il n'y a pas de case libre près du héros",
            default => "un monstre errant aurait surgi, mais il n'a pas pu être placé",
        };
    }

    /**
     * Le jet a-t-il RÉUSSI ? C'est l'`issue` qui le dit — la décision du moteur —,
     * jamais `succes`, qui est ici le NOMBRE de crânes : une épreuve de difficulté 2
     * ratée d'un crâne (`reussite_mixte`) s'annonçait « réussi » puis « rien ne
     * vient », et un meuble resté debout « réussi » aussi. Le quasi-échec est un
     * ÉCHEC (P4 tranchée le 2026-10-19 : fonctionnement du plateau), `rien` est une
     * fouille de zone réussie sans trouvaille. Sans `issue` (payload ancien ou de
     * test), `succes` est lu comme le booléen qu'il était alors.
     *
     * @param  array<string, mixed>  $a
     */
    /**
     * Les affaires d'une consigne (lot K5j), dites juste : « 1 objet », « 3 objets et 30 pièces d'or », « 30 pièces
     * d'or » — jamais « 0 pièces d'or » ni « objet(s) ».
     */
    private static function affairesConsignees(int $objets, int $or): string
    {
        $parts = array_filter([
            $objets > 0 ? $objets.' '.($objets > 1 ? 'objets' : 'objet') : null,
            $or > 0 ? $or.' pièce'.($or > 1 ? 's' : '').' d\'or' : null,
        ]);

        return $parts === [] ? 'rien' : implode(' et ', $parts);
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private static function jetReussi(array $a): bool
    {
        return isset($a['issue'])
            ? in_array($a['issue'], ['reussite', 'rien'], true)
            : ! empty($a['succes']);
    }

    /**
     * Une épreuve : le jet, puis CE QU'ELLE A RENDU.
     *
     * ⚠ Une réussite dit toujours quelque chose, « rien ne vient » compris.
     * Trois des six mécaniques peuvent aboutir dans le vide (dissiper chez un
     * héros sain, soigner un groupe intact, désamorcer une salle déjà purgée) ;
     * `MoteurEpreuves::offre()` cesse désormais de les proposer, mais un menu
     * périmé peut encore les atteindre — et un effet muet est indiscernable
     * d'une panne.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function epreuve(array $a, string $acteurNom): array
    {
        $nom = (string) $a['epreuve'];
        $reussi = self::jetReussi($a);

        $lignes = [[
            'texte' => "{$acteurNom} — {$nom} : ".($reussi ? 'réussi' : 'échoué'),
            'ton' => $reussi ? 'succes' : 'echec',
        ]];

        // ORACLE (First Light, lot C) : la SEULE épreuve qui dit quelque
        // chose sur l'ÉCHEC — les six autres n'ont rien à donner dans cette
        // branche, donc le retour anticipé reste juste pour elles.
        if (($a['oracle'] ?? null) === 'malediction') {
            $lignes[] = [
                'texte' => "{$nom} — Zargon pose la Malédiction de l'Oracle (Mark of Zargon) sur {$acteurNom}",
                'ton' => 'echec',
            ];

            return $lignes;
        }

        if (! $reussi) {
            return $lignes;
        }

        $gains = [];

        if (($a['oracle'] ?? null) === 'benediction') {
            $gains[] = "reçoit la Bénédiction de l'Oracle";
        }

        if ((int) ($a['or'] ?? 0) > 0) {
            $gains[] = $a['or'].' pièces d\'or pour la bourse';
        }

        if (isset($a['objet']['nom'])) {
            $gains[] = $a['objet']['nom'].(empty($a['sac_deborde']) ? '' : ' (sac plein — en dépassement)');
        }

        $soignes = (array) ($a['soin_groupe'] ?? []);
        if ($soignes !== []) {
            $total = array_sum(array_map(fn ($s) => (int) ($s['soin_pv_body'] ?? 0), $soignes));
            $gains[] = "{$total} PV de Body rendus au groupe";
        }

        $conditions = array_filter((array) ($a['retire_condition'] ?? []));
        if ($conditions !== []) {
            $gains[] = 'dissipe '.implode(', ', $conditions);
        }

        $desarmes = count((array) ($a['desarme_pieges_salle'] ?? []));
        if ($desarmes > 0) {
            $gains[] = $desarmes.' piège'.($desarmes > 1 ? 's' : '')
                .' désamorcé'.($desarmes > 1 ? 's' : '').' dans la salle';
        }

        $lignes[] = $gains === []
            ? ['texte' => "{$nom} : rien ne vient.", 'ton' => 'info']
            : ['texte' => "{$nom} — ".implode(' · ', $gains), 'ton' => 'tresor'];

        return $lignes;
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function desamorcage(array $a, string $acteurNom): array
    {
        return $this->issueSimple($a, $acteurNom, 'désamorce le piège', 'déclenche le piège en le manipulant');
    }

    /**
     * « Fouiller — trésor » : une ligne par issue de carte. Le fil de combat
     * n'en affichait AUCUNE — un héros qui perdait 1 PV sur un coffre piégé
     * n'avait strictement aucune explication.
     *
     * L'issue `piege` ne produit rien ici : le payload imbriqué
     * `declenchement` est repris par piegeDeclenche() juste après.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    /**
     * LEVIER — le fil de combat n'en disait RIEN (2026-09-11). Un levier de
     * couloir ouvre souvent une porte hors de vue : sans ligne ici, un jet raté
     * et un jet réussi se ressemblent exactement à l'écran, et le groupe
     * s'éloigne d'un mécanisme qu'il aurait pu retenter.
     *
     * ⚠ Le forçage est RETENTABLE SANS LIMITE — c'est ce qui permet à une salle
     * de ne tenir qu'à ce levier sans jamais se refermer. Le dire fait partie du
     * message, sinon l'échec se lit comme un cul-de-sac.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function levier(array $a, string $acteurNom): array
    {
        $jet = (array) ($a['jet'] ?? []);
        $ouvertes = (array) ($a['portes_ouvertes'] ?? []);

        // Le levier a-t-il CÉDÉ ? C'est `force` qui le dit — la décision du
        // résolveur —, jamais l'issue du jet relue ici : une « réussite mixte »
        // n'ouvre rien (`ResultatJet::estReussi()` ne vaut que pour `reussite`),
        // et ce formateur, qui ne testait que `echec`, l'annonçait « le passage
        // est déjà ouvert » alors que la porte restait close (partie du
        // 2026-10-10, levier (29,18)). Même lecture que `SceneDeTable`.
        if (empty($a['force'])) {
            return [[
                'texte' => "{$acteurNom} force le levier sans succès ("
                    .(int) ($jet['succes'] ?? 0).'/'.(int) ($jet['difficulte'] ?? 0)
                    .') — on peut réessayer',
                'ton' => 'echec',
            ]];
        }

        return [[
            'texte' => $ouvertes === []
                // Réussite sans porte à ouvrir : elle l'était déjà. Le dire
                // évite de chercher un effet qui a eu lieu au tour d'avant.
                ? "{$acteurNom} actionne le levier — le passage est déjà ouvert"
                : "{$acteurNom} actionne le levier : ".count($ouvertes)
                    .(count($ouvertes) > 1 ? ' portes s\'ouvrent' : ' porte s\'ouvre'),
            'ton' => $ouvertes === [] ? 'info' : 'tresor',
        ]];
    }

    /**
     * « Le trône », « L'armoire », « La bibliothèque » — l'article défini d'un meuble du catalogue, en tête de phrase.
     * Le genre se lit sur une liste FERMÉE des meubles fouillables ; un nom absent retombe sur « Le meuble X ».
     */
    private static function leMeuble(string $nom): string
    {
        $bas = mb_strtolower($nom);

        if (preg_match('/^[aeiouyéèêâîôû]/u', $bas) === 1) {
            return "L'{$bas}";
        }

        $feminins = ['bibliothèque', 'table des brasseurs', 'caisse de ravitaillement'];

        if (in_array($bas, $feminins, true)) {
            return "La {$bas}";
        }

        $masculins = ['coffre', 'trône', 'tombeau', "râtelier d'armes"];

        return in_array($bas, $masculins, true) ? "Le {$bas}" : "Le meuble « {$nom} »";
    }

    /**
     * SPAWNLING (lot E2, *Jungles of Delthrak*) : « place a Spawnling tile on the hero's card. The hero's turn immediately
     * ends » — `Classique\Rejetons::poser()`, par la carte errante ou par une note. Partagé avec `LignesEffetsAutomatiques`.
     *
     * @param  array<string, mixed>  $r
     */
    public static function rejetonsPoses(array $r, string $acteurNom): string
    {
        $n = max(1, (int) ($r['nombre'] ?? 1));

        return ($n > 1 ? "{$n} rejetons s'accrochent" : 'Un rejeton s\'accroche').' à '.($r['nom'] ?? $acteurNom)
            .' : son tour s\'arrête ('.(int) ($r['jetons'] ?? $n).' jeton(s) sur sa fiche, 1 PV chacun à chaque fin de tour)';
    }

    private function fouille(array $a, string $acteurNom): array
    {
        $lignes = match ($a['issue'] ?? null) {
            'tresor' => [[
                'texte' => "{$acteurNom} déniche ".(int) ($a['or'] ?? 0).' pièces d\'or',
                'ton' => 'tresor',
            ]],
            'potion' => [[
                'texte' => "{$acteurNom} trouve ".($a['objet']['nom'] ?? 'une potion'),
                'ton' => 'tresor',
            ]],
            'artefact' => [[
                'texte' => "{$acteurNom} met la main sur ".($a['objet']['nom'] ?? 'un artefact').' !',
                'ton' => 'tresor',
            ]],
            // ⚠ `objet` MANQUAIT, et le `default` disait « fouille en vain »
            // pendant que le héros empochait la pièce (signalé par René en
            // partie réelle, 2026-09-11 : « on gagne des items quand on cherche
            // mais le message dit cherche en vain »). C'est l'issue du
            // MOBILIER (`MoteurMobilier::tirerButin()`) — le coffre du deck ne
            // rend que de l'or, des potions et des artefacts, jamais d'objet
            // d'équipement. `ChoixController` la connaissait pourtant déjà
            // (`'objet' => 'mobilier_objet'`) : la narration était juste, le
            // fil de combat mentait. Un `match` sans cas et un `default`
            // rassurant, c'est une issue muette qui se raconte à l'envers.
            'objet' => [[
                'texte' => "{$acteurNom} trouve ".($a['objet']['nom'] ?? 'un objet'),
                'ton' => 'tresor',
            ]],
            // Le FOUILLEUR est nommé : sans lui, « Gobelin surgit du coffre ! » ne dit pas
            // sur qui il tombe (verdict Jungle 2026-10-10 §1).
            // PLUSIEURS figures (mode classique, lot E1 : « 2 Skeletons ») : nommées toutes, dans l'ordre de leur pose.
            'errant' => [[
                // ACTIVATION DES SALLES (lot E2, F9528 q. 10) : la carte lève une salle au lieu d'un surgissement.
                // SPAWNLING (lot E2, Delthrak) : l'errant s'accroche à la fiche du fouilleur, et son tour s'arrête.
                // LE TOUR D'UNE FIGURE POSÉE (lot E2, Morcar q. 9) : la carte fait jouer un sorcier.
                'texte' => isset($a['tour_errant']) ? "{$acteurNom} tire un monstre errant : ".($a['tour_errant']['monstre'] ?? 'une figure').' joue un tour'
                    : (isset($a['rejetons']) ? self::rejetonsPoses((array) $a['rejetons'], $acteurNom) : (array_key_exists('salles_activees', $a)
                    // Jamais vide : sans salle cachée habitée, la carte reste un monstre errant (`appliquerButin()`).
                    ? "{$acteurNom} tire un monstre errant : "
                        .implode(' ; ', array_map(fn ($s) => implode(', ', (array) ($s['monstres'] ?? [])).' se lèvent', (array) $a['salles_activees']))
                    : (count((array) ($a['monstres'] ?? [])) > 1
                    ? self::figuresGroupees(array_map(fn ($m) => (string) ($m['nom'] ?? 'un monstre'), (array) $a['monstres']))
                        ." surgissent du coffre que fouille {$acteurNom} !"
                    : ($a['monstre']['nom'] ?? 'Un monstre')." surgit du coffre que fouille {$acteurNom} !"))),
                'ton' => 'subit',
            ]],
            // CERCUEIL du Tombeau (`ResolveurTour::spawnDuTombeau()`) : le même payload que l'errant, nommé pour ce
            // qui le fait sortir — un mort-vivant du sarcophage, pas un coffre.
            'monstre' => [[
                'texte' => ($a['monstre']['nom'] ?? 'Un mort-vivant')." sort du tombeau que fouille {$acteurNom} !",
                'ton' => 'subit',
            ]],
            // CAISSE DE RAVITAILLEMENT (Against the Ogre Horde p. 5) : butin
            // FIXE au premier chercheur, 4 potions d'un coup — distinct de
            // `objet` (une seule pièce, tirée au hasard dans une table).
            'caisse_ravitaillement' => [[
                'texte' => "{$acteurNom} ouvre la caisse de ravitaillement : 4 Potions de guérison !",
                'ton' => 'tresor',
            ]],
            'piege' => [],
            // NOTE DE QUÊTE (mode classique) : la salle a répondu par une note de l'auteur, que `NotesDeQuete` a déjà
            // annoncée effet par effet (`note_de_quete`). Rien à redire ici — surtout pas « fouille en vain ».
            'note' => [],
            // PLANQUE (lot E2, F6646 p. 7) : la carte de monstre errant ou de danger ne joue pas, et retourne sous le paquet.
            'planque' => [[
                'texte' => 'La planque est sûre : la carte '.(($a['carte_ignoree'] ?? '') === 'errant' ? 'de monstre errant' : 'de danger').' ne joue pas, et retourne sous le paquet',
                'ton' => 'info',
            ]],
            // RICHESSES ELFIQUES (lot E2, F7539 p. 5) : la salle à coffre que le livret ne nomme pas paie sa première fouille.
            'richesses' => [[
                'texte' => "{$acteurNom} trouve ".(int) ($a['or'] ?? 0)." pièces d'or dans le coffre",
                'ton' => 'tresor',
            ]],
            // ÉQUIPEMENT CONFISQUÉ (lot K5j) : le fouilleur reprend SES affaires à la consigne.
            'consigne' => [[
                'texte' => "{$acteurNom} reprend ses affaires confisquées : "
                    .self::affairesConsignees((int) ($a['consigne']['objets'] ?? 0), (int) ($a['consigne']['or'] ?? 0)),
                'ton' => 'tresor',
            ]],
            // ⚠ « En vain » n'est vrai QUE si rien n'était à prendre. Deux cas
            // distincts s'y cachaient : un meuble dont le butin existait mais
            // que PERSONNE du groupe ne pouvait utiliser (`objet_indisponible`,
            // règle de l'étal — « un meuble ne rend plus une potion que
            // personne sur place ne peut boire »), et un errant qu'aucun budget
            // ne permettait de faire sortir. Les dire, c'est la différence
            // entre « il n'y avait rien » et « il y avait quelque chose, pas
            // pour vous ».
            default => [$this->info(match (true) {
                ! empty($a['objet_indisponible']) => "{$acteurNom} ne trouve rien que le groupe puisse utiliser",
                ! empty($a['errant_indisponible']) => "{$acteurNom} fouille — ".self::errantNonPlace((string) ($a['errant_raison'] ?? '')),
                default => "{$acteurNom} fouille en vain",
            })],
        };

        // CLÉ DE LAITON (Mage of the Mirror, F7539 quête 7 note C) : la PREMIÈRE fouille du râtelier qui la porte la donne EN PLUS de sa
        // table (`cle_de_laiton`, posé par `ResolveurTour::resoudreFouilleMobilier()`). Le fil le dit, sinon la clé entre dans le sac
        // sans que personne ne l'ait trouvée.
        if (isset($a['cle_de_laiton']['objet']['nom'])) {
            $lignes[] = ['texte' => "{$acteurNom} trouve aussi une {$a['cle_de_laiton']['objet']['nom']}", 'ton' => 'tresor'];
        }

        // CONTENU FINI (René, 2026-11-07) : le meuble qui vient de rendre son dernier butin quitte le menu. Le fil le
        // dit — sinon « Fouiller : Trône » disparaît de la manette des autres héros sans raison visible.
        if (! empty($a['meuble_vide']) && isset($a['mobilier'])) {
            $lignes[] = $this->info(self::leMeuble((string) $a['mobilier']).' est désormais vide');
        }

        // SIXIÈME SENS (Explorateur) : la carte de piège remise sous le paquet. Elle ne se
        // disait que dans la réponse HTTP (`carte_ecartee`) — ni au fil, ni au rejeu.
        // ⚠ La branche « errant » ne naît plus : un monstre errant tiré reste tiré
        // (décision de René, 2026-10-10). Elle reste pour le REJEU — `journal_combat`
        // relit les `evenements` déjà stockés, qui peuvent porter un
        // `carte_ecartee = 'errant'` d'avant cette date. La supprimer rebaptiserait
        // en « carte de piège » un événement qui était bien un errant.
        // TRÉSOR CACHÉ (lot B) : deux cartes tirées, la meilleure gardée. Le fil le dit, sinon la carte gardée
        // arriverait sans qu'on sache qu'une autre a été repassée sous le paquet.
        if (! empty($a['tresor_cache'])) {
            array_unshift($lignes, $this->info("Trésor caché : {$acteurNom} tire deux cartes et garde la meilleure ; l'autre retourne sous le paquet"));
        }

        // TRÉSOR CACHÉ sans effet : cette salle livre son coffre désigné, qui remplace le tirage — dit, jamais tu.
        if (! empty($a['tresor_cache_sans_effet'])) {
            array_unshift($lignes, $this->info('Trésor caché sans effet : cette salle livre son coffre désigné'));
        }

        if (! empty($a['carte_ecartee'])) {
            array_unshift($lignes, $this->info(
                "Sixième sens : {$acteurNom} remet ".($a['carte_ecartee'] === 'errant' ? 'la carte de monstre errant' : 'la carte de piège')
                .' sous le paquet et en tire une autre',
            ));
        }

        // DÉFI DU CHEVALIER ouvert : la bête a surgi, mais sa frappe attend la réponse. Le fil
        // le dit, sinon le coup arrive plus tard sans qu'on sache d'où il vient.
        if (! empty($a['defi_en_attente'])) {
            $lignes[] = $this->info("La bête attend la réponse du Chevalier avant de frapper {$acteurNom}");
        }

        if (! empty($a['sac_deborde'])) {
            $lignes[] = $this->info('Sac plein : '.($a['objet']['nom'] ?? 'l\'objet').' déborde — à équiper ou à écouler au marché');
        }

        // Caisse de ravitaillement : 4 lignes d'inventaire d'un coup, le sac
        // peut déborder sur N'IMPORTE LAQUELLE — même règle que ci-dessus,
        // appliquée à chacune plutôt qu'à un `objet` unique.
        $debordes = count(array_filter((array) ($a['objets'] ?? []), fn ($o) => ! empty($o['sac_deborde'])));
        if ($debordes > 0) {
            $lignes[] = $this->info("Sac plein : {$debordes} potion(s) débordent — à équiper ou à écouler au marché");
        }

        return $lignes;
    }

    /**
     * Piège déclenché — coffre piégé (`ephemere`) ET pièges de couloir, qui
     * étaient muets eux aussi.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    /**
     * PIÈGES MAGIQUES de Wizards of Morcar (carton « Magic Reference Chart »,
     * lot 1b) — cinq événements qui n'avaient AUCUNE ligne, et dont l'effet
     * (un jeton qui couve, un ouragan, une téléportation) serait sinon muet
     * pour toute la table. Le même patron que `piegeDeclenche()`.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function piegeMagique(array $a, string $acteurNom): array
    {
        $nom = (string) ($a['personnage']['nom'] ?? $acteurNom);
        $piege = (string) ($a['piege']['nom'] ?? "Le piège d'embrasement");

        return match ($a['type'] ?? null) {
            // Jeton posé : « a token remains until the beginning of Zargon's
            // turn » — l'annonce DIT le délai, c'est toute la surprise permise.
            'piege_amorce' => [['texte' => "{$nom} déclenche {$piege} — un jeton de feu couve, il explosera au tour du MJ", 'ton' => 'info']],
            'piege_explosion' => $this->explosionDeFeu($a, $piege),
            // Téléportation : la destination est refusée (occupée, ou salle
            // non découverte) → le piège reste ARMÉ, et le dire compte autant.
            'piege_teleporte' => ! empty($a['teleportation_echouee'])
                ? [$this->info("{$nom} marche sur {$piege} : la case d'arrivée est occupée ou inconnue — le piège reste armé")]
                : [['texte' => "{$piege} téléporte {$nom} à l'autre bout du plateau — désorienté, son tour se termine", 'ton' => 'info']],
            'piege_bourrasque' => $this->bourrasque($a, $nom, $piege),
            'piege_desarme_embrasement' => [[
                'texte' => "{$nom} défausse « ".($a['sort']['nom'] ?? 'un sort')." » — {$piege} est désamorcé",
                'ton' => 'succes',
            ]],
            default => [],
        };
    }

    /**
     * L'explosion d'un jeton d'embrasement amorcé : une ligne par cible (héros
     * ET monstres), défense normale comprise — « pare le coup » quand rien ne
     * passe.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function explosionDeFeu(array $a, string $piege): array
    {
        $cibles = (array) ($a['cibles'] ?? []);

        if ($cibles === []) {
            return [['texte' => "{$piege} explose sur une salle vide", 'ton' => 'info']];
        }

        $lignes = [['texte' => "{$piege} explose sur toute la salle !", 'ton' => 'degats']];

        foreach ($cibles as $cible) {
            $nomCible = (string) ($cible['nom'] ?? 'Un occupant');
            $degats = (int) ($cible['degats'] ?? 0);

            if (($cible['type'] ?? null) === 'monstre') {
                $lignes[] = ! empty($cible['vaincu'])
                    ? ['texte' => "{$nomCible} est vaincu par les flammes", 'ton' => 'mort']
                    : ($degats > 0
                        ? ['texte' => "{$nomCible} encaisse −{$degats} PV", 'ton' => 'degats']
                        : $this->info("{$nomCible} pare le feu"));

                continue;
            }

            $lignes[] = $degats > 0
                ? ['texte' => "{$nomCible} encaisse −{$degats} PV", 'ton' => ! empty($cible['tombe']) ? 'chute' : 'degats']
                : $this->info("{$nomCible} pare le feu");
        }

        return $lignes;
    }

    /**
     * L'ouragan : le déclencheur recule, et CHAQUE autre héros du couloir recule
     * aussi — chacun doit l'apprendre, sinon sa figurine bouge sans qu'il ait
     * rien demandé.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function bourrasque(array $a, string $nom, string $piege): array
    {
        $lignes = [['texte' => "{$piege} : un ouragan dévale le couloir — {$nom} est rejeté en arrière", 'ton' => 'info']];

        foreach ((array) ($a['repousses'] ?? []) as $repousse) {
            $lignes[] = ['texte' => ((string) ($repousse['nom'] ?? 'Un héros')).' est rejeté en arrière par l\'ouragan', 'ton' => 'info'];
        }

        return $lignes;
    }

    /**
     * Un piège IMBRIQUÉ dans une autre action (`declenchement`, `pieges_declenches`,
     * `pieges_esquives`), dit PAR SON TYPE.
     *
     * Les entrées passaient toutes par `piegeDeclenche()` — la phrase de la Fosse et
     * des pièges de sol. Or une entrée de déplacement peut aussi être une esquive, une
     * téléportation, un ouragan, un jeton d'embrasement : chacune a sa phrase dans
     * `ligneType()`, que le piège marché en chemin n'atteignait jamais (une
     * téléportation s'y lisait « se déclenche… s'en tire sans une égratignure »).
     * Une entrée SANS type (les payloads anciens) garde la phrase du piège de sol.
     *
     * @param  array<string, mixed>  $piege
     * @return list<array{texte: string, ton: string}>
     */
    private function lignesPiegeCroise(array $piege, string $acteurNom): array
    {
        if (! isset($piege['type'])) {
            return $this->piegeDeclenche($piege, $acteurNom);
        }

        return $this->ligneType($piege, (string) ($piege['personnage']['nom'] ?? $acteurNom));
    }

    private function piegeDeclenche(array $a, string $acteurNom): array
    {
        // Fosse IGNORÉE (Forme démoniaque, Spiderstep Elixir : « revealed pit
        // traps ») : sans cette ligne, « Fosse se déclenche sur X ! » aurait
        // annoncé une chute qui n'a pas eu lieu.
        if (($a['type'] ?? null) === 'piege_ignore') {
            return [$this->info(($a['personnage'] ?? $acteurNom).' traverse '.($a['piege'] ?? 'la fosse').' sans y tomber')];
        }

        // LOT E4 — PIÈGE DE PORTE (`contexte: porte`) : la porte qui s'ouvre à la main se dit ; ce que la quête en fait (l'autre
        // porte, les figures qui jouent) s'annonce ensuite, par les notes et par les actions des figures.
        if (($a['contexte'] ?? null) === 'porte') {
            $nomHeros = $a['personnage']['nom'] ?? $acteurNom;

            return [['texte' => ($a['piege']['nom'] ?? 'Un piège de porte')." se déclenche à l'ouverture de la porte, par {$nomHeros} !", 'ton' => 'subit']];
        }

        // LOT E4 — CHAUSSE-TRAPPES (`contexte: pas`) : un jet de dé de combat. Un bouclier blanc laisse le pas continuer ; toute
        // autre face l'arrête, sans dégât et sans fin de tour. Un effet qui arrête un pas se dit, comme tout autre.
        if (($a['contexte'] ?? null) === 'pas') {
            $nom = $a['personnage']['nom'] ?? $a['monstre'] ?? $acteurNom;
            $piege = $a['piege']['nom'] ?? 'des chausse-trappes';

            return [['texte' => ! empty($a['arret'])
                ? "{$nom} marche sur {$piege} : le pas s'arrête"
                : "{$nom} marche sur {$piege} et garde son pas (bouclier blanc)", 'ton' => 'info']];
        }

        // CARTE « HAZARD! » du deck : sa phrase est celle de la carte, et elle dit
        // ce qui arrête le tour (« Your turn immediately ends »). Le piège nommé d'un
        // meuble n'a pas de `hazard` : il reste sur le gabarit ci-dessous.
        if (! empty($a['hazard'])) {
            return $this->hazardDeFouille($a);
        }

        // LAME BALANÇOIRE (Against the Ogre Horde p. 4-5) : plusieurs cibles,
        // chacune avec SA PROPRE défense — forme distincte de celle, à cible
        // unique et sans défense, des deux autres pièges de sol. Un effet
        // automatique que rien n'annonce est injouable, et « rien » couvrirait
        // ICI potentiellement plusieurs héros d'un coup : chacun a sa ligne.
        if (! empty($a['zone'])) {
            $piege = $a['piege']['nom'] ?? 'La lame balançoire';
            $lignes = [['texte' => "{$piege} balaie la zone !", 'ton' => 'subit']];

            foreach ((array) ($a['cibles'] ?? []) as $cible) {
                $nomCible = $cible['personnage']['nom'] ?? 'Un héros';
                $degats = (int) ($cible['degats'] ?? 0);

                $lignes[] = $degats > 0
                    ? ['texte' => "{$nomCible} encaisse −{$degats} PV", 'ton' => ! empty($cible['tombe']) ? 'chute' : 'degats']
                    : $this->info("{$nomCible} pare le coup");
            }

            if (($a['cibles'] ?? []) === []) {
                $lignes[] = $this->info('La zone était vide — personne touché');
            }

            return $lignes;
        }

        // PIÈGE PORTEUR D'UN SORT DE DREAD (« Piège de Boule de Flammes », Spirit Queen's Torment) : la ligne du piège, puis le
        // sort qu'il a lancé, rendu par le lecteur des sorts de Dread (en-tête, une ligne par victime, dés rouges compris). Les
        // dégâts ne sont PAS redits ici : ils sont dans la victime du sort.
        if (! empty($a['sort_dread'])) {
            $nomCible = $a['personnage']['nom'] ?? $acteurNom;

            return [
                ['texte' => (($a['piege']['nom'] ?? 'Un piège')." se déclenche sur {$nomCible} !"), 'ton' => 'subit'],
                ...$this->sortDread((array) $a['sort_dread'], $nomCible),
            ];
        }

        $nom = $a['personnage']['nom'] ?? $acteurNom;
        $piege = $a['piege']['nom'] ?? 'Un piège';
        $degats = (int) ($a['degats'] ?? 0);

        $ligneDeclenchement = ['texte' => "{$piege} se déclenche sur {$nom} !", 'ton' => 'subit'];

        // Piège à lances (1 dé) / Chute de blocs (3 dés) : le jet était
        // calculé, publié (`faces`/`touches`), et dessiné nulle part — cette
        // méthode gère aussi bien le piège en action PRINCIPALE que celui
        // IMBRIQUÉ (`declenchement`/`pieges_declenches`), donc les deux
        // chemins récupèrent leurs dés ici, au même endroit.
        if (($des = $this->desJetUnilateral($a, $nom)) !== null) {
            $ligneDeclenchement['des'] = $des;
        }

        $lignes = [$ligneDeclenchement];

        if ($degats > 0) {
            $lignes[] = [
                'texte' => "{$nom} encaisse −{$degats} PV",
                'ton' => ! empty($a['tombe']) ? 'chute' : 'degats',
            ];
        }

        if (! empty($a['condition_appliquee'])) {
            $lignes[] = ['texte' => "{$nom} est ".$a['condition_appliquee'], 'ton' => 'echec'];
        }

        // FOSSE LONGUE (*The Mage of the Mirror* p. 6) : la chute RETIENT le héros dans le trou. Le fil le dit, avec le
        // malus et le seuil de sortie publiés par la décision (`MoteurPieges::declencher()`) — un effet automatique muet
        // est injouable.
        if (! empty($a['dans_la_fosse'])) {
            $sur = implode(' ou ', (array) $a['dans_la_fosse']['sortie_sur']);
            $lignes[] = ['texte' => "{$nom} reste dans la fosse : {$a['dans_la_fosse']['malus_des_combat']} dé de combat de moins, "
                ."et un dé rouge de {$sur} pour se hisser dehors", 'ton' => 'echec'];
        }

        // LIANES AGRIPPANTES : le héros est TENU — et il faut dire COMMENT en
        // sortir, sinon un joueur immobilisé cherche une sortie qui n'est pas là.
        if (! empty($a['retenu'])) {
            $lignes[] = $this->info("{$nom} est retenu par les lianes — lui ou un voisin au contact doit dépenser une action pour les détruire");
        }

        // NATURE ABSORBÉE (Mare d'acide, ou une immunité de feu/froid/acide) : le coup est dit tel. Sans cette
        // branche, « s'en tire sans une égratignure » mentirait sur l'intercepteur — même lecteur, même phrase.
        if (! empty($a['absorbe'])) {
            $lignes[] = $this->info("{$nom} est protégé : le coup (nature ".(string) ($a['type_degat'] ?? '').') est absorbé');
        } elseif ($degats === 0 && empty($a['condition_appliquee'])) {
            $lignes[] = $this->info("{$nom} s'en tire sans une égratignure");
        }

        // GOUFFRE SANS FOND (lot E2) : la chute ne s'arrête pas au fond.
        if (($a['gouffre'] ?? null) !== null) {
            $nomG = $a['personnage']['nom'] ?? $acteurNom;
            $lignes[] = $a['gouffre'] === 'perdu'
                ? ['texte' => "{$nomG} tombe dans le gouffre sans fond… perdu à jamais", 'ton' => 'chute']
                : ['texte' => "{$nomG} se rattrape au bord du gouffre, à terre", 'ton' => 'chute'];
        }

        return $lignes;
    }

    /**
     * CARTE « HAZARD! » du deck de fouille (2021 et 2024) : « You lose 1 Body Point. Your
     * turn immediately ends. » — la flèche ou le trou. Le trou ne dit pas « il s'en sort » :
     * la carte lui accorde son mouvement normal au tour SUIVANT, et c'est dit comme tel.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function hazardDeFouille(array $a): array
    {
        $nom = (string) ($a['personnage']['nom'] ?? 'Le héros');
        $trou = ($a['variante'] ?? null) === 'trou';

        $lignes = [[
            'texte' => $trou
                ? "Le sol cède sous {$nom} : il tombe dans un trou peu profond !"
                : "Une flèche cachée jaillit du mur et frappe {$nom} !",
            'ton' => 'subit',
        ]];

        $degats = (int) ($a['degats'] ?? 0);

        if ($degats > 0) {
            $lignes[] = ['texte' => "{$nom} encaisse −{$degats} PV", 'ton' => ! empty($a['tombe']) ? 'chute' : 'degats'];
        }

        $lignes[] = $this->info($trou
            ? "Son tour s'arrête là — il sortira du trou à son tour suivant, en marchant normalement"
            : "Son tour s'arrête là");

        return $lignes;
    }

    /**
     * LIANES AGRIPPANTES esquivées (Jungles of Delthrak p. 4) : « On a black or
     * white shield, they successfully dodge the vines and may continue their
     * movement. » Le jet se voit — un dé lancé sans suite est tout de même une
     * information, et le piège est désormais CONNU de tous.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function piegeEsquive(array $a, string $acteurNom): array
    {
        $nom = $a['personnage']['nom'] ?? $acteurNom;
        $piege = $a['piege']['nom'] ?? 'Un piège';
        $ligne = ['texte' => "{$piege} jaillit — {$nom} esquive les lianes et poursuit sa route", 'ton' => 'succes'];

        if (($des = $this->desJetUnilateral($a, $nom)) !== null) {
            $ligne['des'] = $des;
        }

        return [$ligne];
    }

    /**
     * Les jets de TERRAIN d'un déplacement (Brasier, Rivière gelée…) : « Any
     * creature who moves through the bonfire must roll 1 combat die » — le dé
     * lancé, et ce qu'il a coûté. Un effet automatique que rien n'annonce est
     * injouable ; le déplacement reste muet pour le reste (le fil raconterait
     * chaque pas).
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function jetsDeTerrain(array $a, string $acteurNom): array
    {
        $lignes = [];

        // Bracers of the Wild / Spiderstep Elixir : ce qui a été franchi sans
        // peine (jamais un pas sur du sol nu — seulement ce qui aurait gêné).
        if (! empty($a['franchit'])) {
            $lignes[] = $this->info("{$acteurNom} passe outre : ".implode(' et ', (array) $a['franchit']));
        }

        // TRAPPE DE TÉLÉPORTATION (EXT-CARTE2) : le franchissement, la jumelle, le dé de passage, et la fin
        // de tour — un effet automatique qui ne se dirait pas ferait croire à un héros disparu.
        if (! empty($a['teleportation']['vers']) && ! empty($a['teleportation']['passage'])) {
            $passage = (array) $a['teleportation']['passage'];
            $lignes[] = $this->info("{$acteurNom} franchit une trappe de téléportation et ressort ailleurs — son tour s'achève");

            if (($passage['jet'] ?? null) === 'crane' && (int) ($passage['degats'] ?? 0) > 0) {
                $retenus = (int) ($passage['retenus'] ?? 0);
                $lignes[] = $retenus > 0
                    ? ['texte' => "{$acteurNom} : un crâne au passage — −{$retenus} PV de Body", 'ton' => 'degats']
                    : $this->info("{$acteurNom} : un crâne au passage, mais aucun PV perdu");
            } else {
                $lignes[] = $this->info("{$acteurNom} : le dé du passage ne fait pas de crâne — aucun mal");
            }
        } elseif (! empty($a['teleportation']['vers'])) {
            // TUNNEL DE GLACE (Frozen Horror) : la même téléportation, sans dé de passage. Elle était MUETTE jusqu'au
            // 2026-10-24 — le héros disparaissait d'une salle pour reparaître dans une autre sans qu'aucune ligne le dise
            // (règle dure : un effet automatique que rien n'annonce est injouable).
            $lignes[] = $this->info("{$acteurNom} s'engouffre dans un tunnel de glace et ressort à l'autre bout");
        }

        foreach ((array) ($a['terrain_jets'] ?? []) as $jet) {
            $terrain = (string) ($jet['terrain'] ?? 'Terrain');
            $degats = (int) ($jet['degats'] ?? 0);

            $lignes[] = $degats > 0
                ? ['texte' => "{$acteurNom} traverse : {$terrain} — −{$degats} PV", 'ton' => 'degats']
                : $this->info("{$acteurNom} traverse : {$terrain} — aucun mal");
        }

        // COURANT PORTEUR (*Spirit Queen's Torment* q. 11 note C, lot H des restes, 2026-10-29) : le gain pris à la première entrée,
        // dit en cases. Un bonus qui ne se dirait pas ferait croire à un déplacement plus long que la carte.
        if (! empty($a['bonus_courant'])) {
            $gain = (int) $a['bonus_courant'];
            $lignes[] = $this->info("{$acteurNom} profite du courant porteur : +{$gain} cases de déplacement ce tour");
        }

        // VENTS DE COULOIR (*The Tower of Air* q. 12, lot H des restes, 2026-10-29) : le dé de combat à la fin du mouvement, et ce
        // qu'il décide — un choix qui s'ouvre, ou Zargon qui pousse. Un souffle muet ferait croire à un héros déplacé sans raison.
        if (! empty($a['vent'])) {
            $vent = (array) $a['vent'];
            $nomCases = (int) ($vent['cases'] ?? 2);

            if (($vent['face'] ?? null) === 'bouclier') {
                $lignes[] = match ($vent['etat'] ?? null) {
                    'choix' => $this->info("{$acteurNom} sent le vent : un bouclier — il choisit vers où il se pousse ({$nomCases} cases)"),
                    default => $this->info("{$acteurNom} sent le vent : un bouclier, mais aucune case où il peut le pousser"),
                };
            } elseif (($vent['etat'] ?? null) === 'zargon') {
                $direction = (string) ($vent['direction'] ?? 'e');
                $lignes[] = $this->info("Zargon pousse {$acteurNom} de {$nomCases} cases vers ".MoteurVents::NOMS[$direction].' — un crâne du vent');
            } else {
                $lignes[] = $this->info("Zargon ne trouve aucune case où pousser {$acteurNom} : le vent retombe");
            }
        }

        // SOL MEUBLE (*Spirit Queen's Torment* q. 10 note B, lot H des restes, 2026-10-29) : un dé de déplacement IMPAIR enlise le
        // héros sur sa première case (1 PV de Body) ; un dé PAIR le dégage. Un enlisement muet ferait croire à un héros planté sans
        // raison : c'est un effet automatique, il s'annonce.
        if (! empty($a['enlisement_sol'])) {
            $enlisement = (array) $a['enlisement_sol'];
            $terrain = (string) ($enlisement['terrain'] ?? 'le sol meuble');

            if (($enlisement['etat'] ?? null) === 'degage') {
                $lignes[] = $this->info("{$acteurNom} se dégage de {$terrain} : son dé de déplacement est pair");
            } else {
                $degats = (int) ($enlisement['degats'] ?? 0);

                $lignes[] = [
                    'texte' => "{$acteurNom} s'enlise dans {$terrain} : son dé de déplacement est impair, sa marche s'arrête ici"
                        .($degats > 0 ? " — −{$degats} PV" : ' — aucun mal'),
                    'ton' => $degats > 0 ? 'degats' : 'echec',
                ];
            }
        }

        return $lignes;
    }

    /**
     * Le CHOIX du héros après un bouclier de vent (lot H des restes) : la direction, les cases, les pièges et jets de la poussée.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function poussePeVent(array $a, string $acteurNom): array
    {
        $direction = (string) ($a['direction'] ?? 'e');
        $lignes = [$this->info("{$acteurNom} se laisse porter vers ".MoteurVents::NOMS[$direction].' par le vent — '.(int) ($a['cases'] ?? 2).' cases')];

        foreach ((array) ($a['terrain_jets'] ?? []) as $jet) {
            $terrain = (string) ($jet['terrain'] ?? 'Terrain');
            $degats = (int) ($jet['degats'] ?? 0);

            $lignes[] = $degats > 0
                ? ['texte' => "{$acteurNom} traverse : {$terrain} — −{$degats} PV", 'ton' => 'degats']
                : $this->info("{$acteurNom} traverse : {$terrain} — aucun mal");
        }

        return $lignes;
    }

    /**
     * Un MONSTRE qui traverse un terrain qui blesse (Brasier : « Any creature »).
     *
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function terrainMonstre(array $a): array
    {
        $monstre = (string) ($a['monstre'] ?? 'Un monstre');
        $lignes = [];

        foreach ((array) ($a['jets'] ?? []) as $jet) {
            $terrain = (string) ($jet['terrain'] ?? 'Terrain');
            $degats = (int) ($jet['degats'] ?? 0);

            $lignes[] = $degats > 0
                ? ['texte' => "{$monstre} traverse : {$terrain} — −{$degats} PV", 'ton' => 'degats']
                : $this->info("{$monstre} traverse : {$terrain} — aucun mal");
        }

        if (! empty($a['vaincu'])) {
            $lignes[] = ['texte' => "{$monstre} succombe aux flammes", 'ton' => 'mort'];
        }

        return $lignes;
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{texte: string, ton: string}>
     */
    private function issueSimple(array $a, string $acteurNom, string $reussite, string $echec): array
    {
        // Même lecture que `jetReussi()` : un saut de fosse raté d'un crâne
        // (`reussite_mixte`, `succes` = 1) s'annonçait « franchit la fosse » pendant
        // que le héros tombait. `succes` n'est un booléen que sans `issue`.
        $ok = isset($a['issue'])
            ? in_array($a['issue'], ['reussite', 'reussi'], true)
            : ! empty($a['succes']);

        return [[
            'texte' => $acteurNom.' '.($ok ? $reussite : $echec),
            'ton' => $ok ? 'succes' : 'echec',
        ]];
    }

    /**
     * Lot E2 (*First Light* q. 6) : le coup d'une figure de la bataille sur une autre.
     *
     * @return list<array{texte: string, ton: string}>
     */
    private function ligneBataille(array $a): array
    {
        $qui = (string) ($a['monstre'] ?? 'Un guerrier').(isset($a['maitre']) ? ' (dirigé par '.$a['maitre'].')' : '');
        $cible = (string) ($a['cible'] ?? '');
        if ($cible === '') {
            return [$this->info("{$qui} reste sur place")];
        }
        if (empty($a['attaque'])) {
            return [$this->info("{$qui} marche vers {$cible} sans l'atteindre")];
        }
        if (! empty($a['cible_vaincue'])) {
            return [['texte' => "{$qui} terrasse {$cible} !", 'ton' => 'mort']];
        }

        return [(int) ($a['degats'] ?? 0) > 0
            ? ['texte' => "{$qui} frappe {$cible} (−".(int) $a['degats'].' PV)', 'ton' => 'degats']
            : ['texte' => "{$cible} pare le coup de {$qui}", 'ton' => 'pare']];
    }

    /** @return array{texte: string, ton: string} */
    private function info(string $texte): array
    {
        return ['texte' => $texte, 'ton' => 'info'];
    }
}
