<?php

declare(strict_types=1);

namespace App\Partie;

use App\Engine\Des\DeRouge;
use App\Engine\Combat;
use App\Engine\Deplacement;
use App\Engine\Des\FaceDeCombat;
use App\Engine\Des\LanceurDes;
use App\Engine\DureeEffet;
use App\Engine\JetCompetence;
use App\Engine\MotsClesEquipement;
use App\Engine\MotsClesMobilier;
use App\Engine\MotsClesQuete;
use App\Engine\MotsClesSort;
use App\Engine\MotsClesSortDread;
use App\Engine\MotsClesTalent;
use App\Engine\ReactionEffet;
use App\Engine\RegainEffet;
use App\Engine\ResultatAttaque;
use App\Engine\SortMental;
use App\Engine\TypeDegat;
use App\Engine\TypeFigurine;
use App\Events\BarkDiffuse;
use App\Events\EtatGroupeDiffuse;
use App\Events\JournalCombatDiffuse;
use App\Events\MjReflechit;
use App\Events\NarrationDiffusee;
use App\Events\SceneTable as SceneTableEvent;
use App\Models\Carte;
use App\Models\Condition;
use App\Models\Epreuve;
use App\Models\EtatPersonnageQuete;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\GroupeMercenaire;
use App\Models\InstanceMonstre;
use App\Models\Inventaire;
use App\Models\Mercenaire;
use App\Models\Mobilier;
use App\Models\Monstre;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Piege;
use App\Models\Quete;
use App\Models\Sort;
use App\Models\SortDread;
use App\Models\Terrain;
use App\Partie\Classique\NotesDeQuete;
use App\Partie\Audio\BanqueBarks;
use App\Partie\Fouille\DeckFouille;
use App\Partie\Narration\BibliothequeNarration;
use App\Partie\Votes\VoteGroupe;
use App\Support\Journal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Résolution d'une option de menu VALIDÉE pendant une quête (doc 11 §4) —
 * le moteur fait autorité, l'IA ne résout jamais une mécanique :
 *
 *  - deplacement : Engine\Deplacement (base + 1d6) + plus court chemin
 *    orthogonal sur la grille (cases occupées infranchissables) — chaque
 *    case TRAVERSÉE peut déclencher un piège caché (MoteurPieges) ;
 *  - attaque     : Engine\Combat, cible monstre actif ADJACENT (orthogonal) ;
 *  - jet         : Engine\JetCompetence (Body/Mind, difficulté 1-4) — la
 *    fouille réussie révèle les pièges cachés autour du héros ;
 *  - desamorcage / franchissement : options de piège du MenuMoteur (doc 10
 *    §4), jets de Body résolus ici ;
 *  - sort / parchemin / concentration : sorts des héros (doc 02, MoteurSorts) —
 *    degats à DISTANCE via Engine\Combat (tir ami possible, S3), mental via
 *    Engine\SortMental (binaire S2, Mind 0 immunisé), utilitaires en
 *    conditions (`personnage_conditions`) relues ici même ; parchemin
 *    consommé dans TOUS les cas (jet de Mind pour un non-lanceur, S1) ;
 *    concentration (S6) sacrifie le tour pour récupérer un sort épuisé ;
 *  - dialogue / action / attente : journal seulement.
 *
 * Le héros est marqué a_joue ; l'ordre d'initiative figé (C1) est imposé.
 * Quand tous les héros ont joué, la phase des monstres SCRIPTÉS se déroule
 * (C2 : se rapprocher du héros le plus proche, attaquer si adjacent — résolu
 * par le moteur, jamais par le LLM), puis un nouveau tour commence.
 * Fin de quête détectée : tous les monstres vaincus → quête terminée, retour
 * au hub, or du butin du gabarit versé au pot commun — et montée de niveau
 * si la quête est un jalon (sous_boss / boss_final, MonteeNiveau). Tous les
 * héros tombés → quête échouée, retour au hub.
 */
final class ResolveurTour
{
    /** Difficulté du jet de Body pour désamorcer (départ playtest, doc 10 §10). */
    public const DIFFICULTE_DESAMORCAGE = 1;

    /** Difficulté du jet de Body pour franchir une fosse (départ playtest). */
    public const DIFFICULTE_FRANCHISSEMENT = 2;

    /**
     * Coût en points de déplacement d'un SAUT au-dessus d'une fosse (E3) :
     * sauter fait partie du mouvement — héros → fosse → réception = 2 cases.
     */
    public const COUT_FRANCHISSEMENT = 2;

    /**
     * Identifiants d'option qui fouillent la ZONE (doc 14 §3.1) : la fouille
     * ordinaire et celle du Moine, qui ne peut pas rater. Les deux révèlent
     * pièges et portes secrètes — le tester sur le seul `fouiller` a failli
     * faire de *Parler à la Pierre* un jet sans découverte.
     *
     * @var list<string>
     */
    private const OPTIONS_FOUILLE_ZONE = ['fouiller', 'fouiller_pierre'];

    /**
     * Issues du deck de fouille, nommées ici parce que *Trésor sans Péril* est
     * le premier lecteur à devoir les TRIER : sa carte laisse passer les
     * errants et les pièges, et s'arrête au premier gain. Les autres chemins se
     * contentaient de les appliquer une à une.
     */
    private const ISSUE_TRESOR = 'tresor';

    private const ISSUE_POTION = 'potion';

    private const ISSUE_PIEGE = 'piege';

    private const ISSUE_ERRANT = 'errant';

    /** Motifs d'un coup SANS EFFET (`immuniteDuCoup()`), lus par le payload et l'annonce. */
    private const SANS_EFFET_SOURCE = 'source';

    private const SANS_EFFET_INVULNERABLE = 'invulnerable';

    /** Clé d'effet de sort du *Trésor sans Péril* (parchemin, doc 16 §9.2). */
    private const EFFET_PIOCHE_SANS_PERIL = 'pioche_sans_peril';

    /** Clé d'effet de la *Récupération Psychique* : tous les Mind perdus. */
    private const EFFET_RESTAURE_PV_MIND = 'restaure_pv_mind';

    /** Clé d'effet de l'*Éclair* : un rayon, donc une direction et non une cible. */
    private const EFFET_RAYON = 'rayon';

    /**
     * Combien de rounds consécutifs la phase des monstres rejoue d'elle-même quand AUCUN héros (ni allié)
     * ne peut agir à l'ouverture — gelés, étourdis ou transformés en loup. Voir `phaseMonstres()`. Le plus
     * long gel possible est la réserve d'un Sorcier (5 cartes) : la borne ne sert qu'à garantir qu'une boucle
     * ne s'écrit pas d'elle-même si un futur état « sans tour » n'avait pas de fin.
     */
    private const ROUNDS_SANS_HEROS_MAX = 8;

    /** Au moins un héros tient encore debout : la quête continue. */
    public const CHUTE_DEBOUT = 'debout';

    /**
     * Tout le monde est à terre, mais une réaction attend une réponse qui peut
     * relever quelqu'un : le verdict est REPORTÉ, pas rendu.
     */
    public const CHUTE_SUSPENDUE = 'suspendu';

    /** Tout le monde est à terre et plus rien ne peut l'empêcher : quête échouée. */
    public const CHUTE_TPK = 'tpk';

    /**
     * Source dédiée pour `MoteurDegats::infligerAHeros()` — un danger de TERRAIN
     * (Glissière de glace, Chambre forte de glace, doc 18 §4), jamais un coup.
     *
     * ⚠ N'est PAS une constante de `MoteurDegats` : `infligerAHeros()` prend une
     * chaîne quelconque, et `MoteurDegats.php` appartient à un autre chantier en
     * cours (voir le rapport de cette phase). Elle joue exactement le même rôle
     * que `MoteurDegats::SOURCE_POISON`/`SOURCE_ETREINTE` — une clé DISTINCTE
     * pour que `degats_subis` ne mélange jamais un dégât de décor à un poison,
     * et une chaîne absente de `ReactionEffet::SOURCES_REACTIVES` (liste blanche
     * : ne pas y figurer suffit à ne jamais offrir de réaction hors tour).
     */
    private const SOURCE_DEGATS_TERRAIN = 'terrain';

    /*
     * ⚠ Les quatre constantes de NOM qui vivaient ici (NOEUD_FRENESIE,
     * NOEUD_COUP_PUISSANT, NOEUD_GARDE_TENACE, NOEUDS_AVANTAGE_MIND) sont
     * supprimées depuis le 2026-08-23 : les talents se lisent par MÉCANIQUE,
     * via `Talents`. Câblés sur le nom, ces lecteurs ne reconnaissaient que le
     * nœud de la classe historique — *Esquive* (rogue), *Garde haute*
     * (chevalier), *Coup sauvage* (berserker), *Prestance*, *Méditation*…
     * portaient la bonne mécanique et ne faisaient rien du tout.
     */

    public function __construct(
        private readonly LanceurDes $des,
        private readonly EtatGroupe $etatGroupe,
        private readonly MoteurPieges $pieges,
        private readonly MoteurPortes $portes,
        private readonly MoteurMobilier $mobilier,
        private readonly MoteurEpreuves $epreuves,
        private readonly MoteurSorts $sorts,
        private readonly MoteurDread $dread,
        private readonly MoteurDegats $degats,
        private readonly MoteurReactions $reactions,
        private readonly CapacitesInnees $capacites,
        private readonly Talents $talents,
        private readonly StylesElementaires $styles,
        private readonly MonteeNiveau $monteeNiveau,
        private readonly ClotureCampagne $cloture,
        private readonly Sauvegarde $sauvegarde,
        private readonly BanqueBarks $barks,
        private readonly Equipement $equipement,
        private readonly DeckFouille $deck,
        private readonly MoteurCharges $charges,
        private readonly BibliothequeNarration $narration,
        private readonly DonObjet $donObjet,
        private readonly SeanceEchange $seanceEchange,
        private readonly AnnoncesTalents $annonces,
        private readonly MoteurOracle $oracle,
        private readonly FaveursHopekins $faveurs,
        private readonly DeplacementHeros $deplacement,
        private readonly ReactionsMj $reactionsMj,
        private readonly SauteTourMonstre $sauteTour,
        private readonly TirTraversant $tirTraversant,
        private readonly MoteurDormants $dormants,
    ) {}

    /**
     * Déplacements de figurines de la résolution courante, pour l'animation
     * case-par-case côté table (E4) : chaque entrée = {type, id, depart, chemin}.
     * Réinitialisé à chaque `resoudre` ; diffusé DANS l'état (`EtatGroupeDiffuse`).
     *
     * @var list<array{type: string, id: int, depart: array{x: int, y: int}, chemin: list<array{x: int, y: int}>}>
     */
    private array $mouvementsAnime = [];

    /**
     * Les figurines qui ont MARCHÉ dans la résolution courante (`type:id`).
     *
     * ⚠ Lu par ceux qui montent les scènes de table (2026-09-17) : une scène
     * dont la figurine vient de marcher doit attendre la fin de cette marche.
     * La scène (petit message) arrive couramment AVANT l'état qui porte les
     * trajets (gros message, deux workers) — mesuré : 756 ms d'avance. La table
     * ne peut donc pas déduire « il y a une marche à attendre » de ce qu'elle a
     * déjà reçu : le serveur le lui dit.
     *
     * @return list<string>
     */
    public function figuresEnMarche(): array
    {
        return array_values(array_unique(array_map(
            fn (array $m) => $m['type'].':'.$m['id'],
            $this->mouvementsAnime,
        )));
    }

    /**
     * Événement GLACE de la résolution courante — canal latéral entre
     * `tronquerSurGlace()` (qui le remplit au contact d'une Glace glissante /
     * Glissière de glace) et le reste de `resoudreDeplacement()`/`resoudre()`
     * (qui le lit pour infliger les dégâts, publier l'annonce et FORCER le
     * créneau à `tour`). Même patron que `$mouvementsAnime` : une méthode qui
     * ne retourne qu'un chemin tronqué (comme `tronquerSurChausseTrappes()`)
     * n'a pas de second canal pour dire CE QUI s'est passé.
     *
     * Réinitialisé à chaque `resoudre()`, comme `$mouvementsAnime`.
     *
     * @var array{terrain: string, x: int, y: int, chute: bool, fin_tour: bool, degats_pv_body: int}|null
     */
    private ?array $evenementGlace = null;

    /**
     * « Their turn immediately ends » (livret p. 14, contrat « Les trois
     * pièges de sol », 2026-09-24) : la fosse, le piège à lances ET la chute
     * de blocs ferment le tour ENTIER — pas seulement le déplacement — dès
     * qu'ils se déclenchent, quel que soit le chemin qui les a fait mordre
     * (marché dessus, désamorçage raté, saut raté). MÊME MÉCANISME que
     * `$evenementGlace['fin_tour']` juste au-dessus (un flag posé pendant la
     * résolution, lu une seule fois pour forcer `$creneauEffectif = 'tour'`) :
     * un piège de sol n'a pas de canal de retour dédié pour le dire autrement,
     * et dupliquer une seconde variable « à la glace » aurait recopié la
     * règle plutôt que de la lire au même endroit.
     *
     * ⚠ EXCEPTION délibérée : une Chute de blocs déclenchée SOUS LE HÉROS QUI
     * MARCHE dessus ne pose PAS ce flag tout de suite — il doit d'abord
     * choisir où s'écarter (livret p. 14 : « the hero then decides to move
     * ahead or move back »), et c'est CE choix (`s_ecarter_du_bloc`, créneau
     * `tour`) qui ferme le tour. Voir `resoudreDeplacement()`.
     */
    private bool $finTourPiegeSol = false;

    /**
     * SABLES MOUVANTS (*The Mage of the Mirror* p. 29) : « This ends the hero's turn. »
     * Posé par le résolveur du saut / de la défausse quand il vient de clore le tour du
     * héros (dernier objet abandonné, ou héros tombé faute d'en avoir), lu une seule fois
     * pour forcer `$creneauEffectif = 'tour'` — le MÊME mécanisme que `$finTourPiegeSol`,
     * dans une variable à part parce que la cause n'est pas un piège de sol.
     */
    private bool $finTourSables = false;

    /**
     * PORTE FORCÉE MANQUÉE (Kellar's Keep, F4543 p. 19 note A, p. 25 note D ; grille de fer, F7539 quête 10 note G, avec la
     * même fin de tour — décision du plan restes 2026-10-29) : « If they fail to open the door, their turn ends. » Posé par
     * `resoudreForcerPorte()` quand le jet n'atteint pas la condition, lu une seule fois dans le MÊME calcul de créneau que
     * les deux drapeaux ci-dessus — l'ouverture elle-même reste une interaction libre.
     */
    private bool $finTourPorteForcee = false;

    /** Les sables mouvants — construit avec LE lanceur de ce résolveur, pour que le dé du saut soit le sien. */
    private ?MoteurSables $moteurSables = null;

    private function sables(): MoteurSables
    {
        return $this->moteurSables ??= new MoteurSables($this->des, $this->equipement);
    }

    /** La fosse longue (sortie sur dé rouge) — construite avec LE lanceur de ce résolveur, comme les sables. */
    private ?MoteurFosseLongue $moteurFosse = null;

    private function fosse(): MoteurFosseLongue
    {
        return $this->moteurFosse ??= new MoteurFosseLongue($this->des);
    }

    /**
     * `resultat.type` d'une action SUSPENDUE sur une *Vision du futur* : le jet
     * est tombé, le héros doit répondre AVANT que rien ne s'applique. Lu par
     * `ExecutionChoix` (pas de narration, pas de menu suivant : l'action n'a pas
     * eu lieu) et par les manettes (`resultat.type`, contrat §Réactions).
     */
    public const TYPE_JET_EN_ATTENTE = 'jet_en_attente';

    /**
     * VISION DU FUTUR (2026-10-08) — le héros dont les jets d'ATTAQUE peuvent
     * être suspendus par cette résolution (`null` hors action de héros). Posé par
     * `resoudre()` pour toute option d'attaque, jamais pour la phase des monstres.
     */
    private ?int $herosEnJet = null;

    /** Rang de la frappe en cours dans l'action (un balayage en compte plusieurs). */
    private int $rangFrappe = 0;

    /**
     * LES MÉTÉORES DUS par l'action en cours (`MoteurMeteore::declencheur()`) : `instance_id`, `heros_id` et
     * `des_attaque`. Empilés quand l'attaque ou le sort d'un héros a été RÉSOLU, et joués APRÈS l'action
     * (`resoudreMeteoresDus()`), jamais pendant : un météore qui abattrait le héros au milieu de son propre
     * balayage casserait l'action. Éphémère par nature (une résolution = une requête), vidé à l'entrée et à la
     * sortie de `resoudre()` : jamais durable, donc jamais en cache.
     *
     * @var list<array{instance_id: int, heros_id: int, des_attaque: int}>
     */
    private array $meteoresDus = [];

    /**
     * Jets d'attaque DÉJÀ tombés, rejoués dans l'ordre à la reprise d'une action
     * suspendue : `[{faces_attaque: list<string>|null, faces_defense: list<string>}]`.
     * `faces_attaque: null` = le héros a relancé, on ne rejoue que SA volée.
     *
     * @var list<array<string, mixed>>
     */
    private array $attaquesImposees = [];

    /**
     * @param  array<string, mixed>  $option  option du dernier menu proposé (déjà validée)
     * @param  array<string, mixed>  $parametres  paramètres du client (ex. destination x/y)
     * @return array<string, mixed> résultat moteur (echo + narration)
     */
    /**
     * REPRISE d'une action suspendue sur une *Vision du futur* : la même
     * résolution, avec les jets d'attaque déjà tombés rejoués dans l'ordre —
     * voir `JetEnAttente`. ⚠ La liste est vidée en `finally` : un résolveur
     * réutilisé ne doit jamais rejouer les dés d'une action précédente.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  list<array<string, mixed>>  $attaquesImposees
     * @return array<string, mixed>
     */
    public function resoudreAvecJets(Groupe $groupe, Personnage $personnage, array $option, array $parametres, array $attaquesImposees): array
    {
        $this->attaquesImposees = array_values($attaquesImposees);

        try {
            return $this->resoudre($groupe, $personnage, $option, $parametres);
        } finally {
            $this->attaquesImposees = [];
        }
    }

    /**
     * Des valeurs de `FaceDeCombat` (JSON de l'offre) → faces, ou `null`.
     *
     * @param  list<string>|null  $valeurs
     * @return list<FaceDeCombat>|null
     */
    private static function facesDepuis(?array $valeurs): ?array
    {
        return $valeurs === null
            ? null
            : array_map(static fn (string $v) => FaceDeCombat::from($v), array_values($valeurs));
    }

    /**
     * Dépose l'offre d'une *Vision du futur* sur un jet d'attaque tombé, avec de
     * quoi REJOUER l'action : l'option, ses paramètres, et tous les jets déjà
     * tombés dans cette action (les précédents rejoués tels quels, celui-ci
     * montré au joueur).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function suspendreAction(Groupe $groupe, Personnage $personnage, array $option, array $parametres, JetEnAttente $attente): array
    {
        $attaques = array_values($this->attaquesImposees);
        $attaques[] = ['faces_attaque' => $attente->facesAttaque, 'faces_defense' => $attente->facesDefense];

        // MODE ARÈNE (lot T4) : une tuile CRÂNE offerte — sa propre offre, pas la Vision du futur.
        if ($attente->trophee !== null) {
            return app(MoteurReactions::class)->suspendreTropheeCrane($groupe, $personnage, $option, $parametres, $attaques, $attente);
        }

        return app(MoteurReactions::class)->suspendreAttaque(
            $groupe, $personnage, $option, $parametres, $attaques, $attente,
        );
    }

    public function resoudre(Groupe $groupe, Personnage $personnage, array $option, array $parametres = []): array
    {
        $this->herosEnJet = null;
        $this->rangFrappe = 0;
        $this->meteoresDus = [];
        $this->mouvementsAnime = [];
        $this->evenementGlace = null;
        $this->finTourPiegeSol = false;
        $this->finTourSables = false;
        $this->finTourPorteForcee = false;
        // Tampon vidé À L'ENTRÉE aussi : une résolution précédente refusée en
        // cours de route (422) n'a jamais atteint le vidage de la sortie, et ses
        // annonces s'afficheraient sur l'action de quelqu'un d'autre.
        $this->annonces->vider();
        app(TamponCharges::class)->vider();
        app(TamponFaveurs::class)->vider();
        app(TamponAnnonces::class)->vider();
        $quete = $groupe->phase === 'quete' ? $groupe->queteCourante : null;

        if ($quete === null || $quete->etat !== 'en_cours') {
            throw ValidationException::withMessages(['groupe' => 'Aucune quête en cours.']);
        }

        // INVISIBILITÉ (Spells of Protection, 2026-10-06) : « While invisible,
        // you may not attack » — refusé AVANT toute variante de la frappe, au
        // même prédicat que le menu (`MenuMoteur::estAttaqueDuHeros()`). Le
        // garde de `frapper()` reste en dessous : deux gardes, un seul prédicat.
        // Ne s'applique pas aux sorts ni aux options d'allié (autre menu).
        if (MenuMoteur::estAttaqueDuHeros($option)
            && ($raison = $this->sorts->raisonAttaqueInterdite($personnage)) !== null) {
            throw ValidationException::withMessages(['option_id' => $raison]);
        }

        // GRÉSIL AVEUGLANT (Storm Master) : « may not […] cast spells » — refusé
        // au même prédicat que le menu (`MenuMoteur::estLancerDeSort()`).
        if (MenuMoteur::estLancerDeSort($option) && $this->sorts->sortsInterdits($personnage)) {
            throw ValidationException::withMessages([
                'option_id' => "{$personnage->nom} est aveuglé par le grésil : aucun sort avant le prochain tour du MJ.",
            ]);
        }

        $etats = $quete->etatsPersonnages()->get();
        $etat = $etats->firstWhere('personnage_id', $personnage->id);
        // La case du héros AVANT l'action : les notes de quête « entrée » comparent avec celle d'après.
        $positionAvant = $etat?->position_x === null ? null : ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];

        if ($etat === null) {
            throw ValidationException::withMessages(['personnage_id' => 'Ce héros ne participe pas à la quête en cours.']);
        }
        if ($etat->tombe) {
            throw ValidationException::withMessages(['personnage_id' => 'Ce héros est tombé : il ne peut plus agir ce tour.']);
        }

        // ENDORMI (lot E4, remarque 5) : le menu ne lui offre que « Dormir — passer le tour » (`MenuMoteur::generer()`) ; le
        // reste est refusé ICI, avant toute dépense — une option qui jouerait « tour sauté » ment sur ce qu'elle fait.
        if (($option['id'] ?? null) !== 'attendre' && $this->dread->herosSousCondition($personnage, 'Endormi')) {
            throw ValidationException::withMessages(['option_id' => "{$personnage->nom} dort : il ne peut que passer son tour."]);
        }
        // MANŒUVRE (lettre du livret, 2026-11-12) : une manœuvre joue alors que l'activation est déjà jouée — `a_joue`
        // ne ferme que l'activation, et la main de la manœuvre est lue par `manoeuvre_arene` (`OrdreDuTour`).
        if ($etat->a_joue && ! $etat->manoeuvre_arene) {
            throw ValidationException::withMessages(['personnage_id' => 'Ce héros a déjà agi ce tour.']);
        }

        $this->verifierInitiative($groupe, $quete, $personnage, $etats);

        // ARÈNE, lot T5 : pendant la manœuvre du combattant seul, rien d'autre que ce que le menu forcé offre
        // (`ManoeuvreSolo::TYPES_PERMIS`) — et la frappe à 2 dés n'existe qu'avant le premier pas.
        if ($etat->manoeuvre_arene) {
            $type = (string) ($option['type'] ?? '');

            if (! in_array($type, \App\Partie\Arene\ManoeuvreSolo::TYPES_PERMIS, true)
                || ($type === \App\Partie\Arene\ManoeuvreSolo::TYPE_ATTAQUE && ($etat->a_deplace || $etat->deplacement_restant !== null))) {
                throw ValidationException::withMessages([
                    'option_id' => 'Manœuvre de combattant seul : se déplacer OU frapper à 2 dés, rien d\'autre.',
                ]);
            }
        } elseif (($option['type'] ?? null) === \App\Partie\Arene\ManoeuvreSolo::TYPE_ATTAQUE) {
            throw ValidationException::withMessages(['option_id' => 'Aucune manœuvre n\'est ouverte.']);
        }

        // SABLES MOUVANTS (F7539 p. 29) : un héros ENLISÉ n'a que les gestes de la règle.
        // Le menu n'en propose pas d'autres (`MoteurSables::menuForce()`) ; ce garde-fou
        // refuse l'option forgée ou périmée qui, elle, aurait déjà traversé le contrôleur.
        if ($etat->enlise !== null) {
            $permis = ($etat->enlise['phase'] ?? null) === MoteurSables::PHASE_DEFAUSSE
                ? ['defausse_sables']
                : ['sortie_sables', 'attente'];

            if (! in_array((string) ($option['type'] ?? ''), $permis, true)) {
                throw ValidationException::withMessages([
                    'option_id' => ($etat->enlise['phase'] ?? null) === MoteurSables::PHASE_DEFAUSSE
                        ? 'Vous vous enlisez : abandonnez d\'abord les objets que les sables vous demandent.'
                        : 'Vous êtes enlisé : vous ne pouvez que vous hisser hors des sables à votre tour.',
                ]);
            }
        }

        // ANNEAU DE SORT (René, 2026-11-05) : tant que la déclaration est due, rien d'autre. Le menu n'offre qu'elle
        // (`MoteurAnneauDeSort::menuForce()`) ; ce garde-fou refuse l'option forgée ou périmée.
        if (($option['type'] ?? null) !== MoteurAnneauDeSort::TYPE
            && app(MoteurAnneauDeSort::class)->declarationAttendue($groupe, $personnage, $etat)) {
            throw ValidationException::withMessages([
                'option_id' => 'Choisissez d\'abord le sort que garde votre Anneau de Sort.',
            ]);
        }

        // VISION DU FUTUR (2026-10-08) : tant qu'un jet attend la réponse du héros
        // — son d6 de déplacement, ou une action suspendue —, RIEN d'autre ne se
        // joue pour lui : « le serveur attend sa réponse AVANT d'appliquer le
        // résultat ». La fenêtre est bornée (`ReactionEffet::FENETRE_SECONDES`) et
        // son expiration reprend l'action avec le jet d'origine : jamais un groupe figé.
        if (($etat->reaction_en_attente['action'] ?? null) === ReactionEffet::RELANCE_JET) {
            throw ValidationException::withMessages([
                'reaction' => 'Réponds d\'abord à la Vision du futur qui t\'est proposée : ton jet attend ta décision.',
            ]);
        }

        // Les frappes de CETTE action peuvent être suspendues (`frapper()`).
        if (MenuMoteur::estAttaqueDuHeros($option)) {
            $this->herosEnJet = (int) $personnage->id;
        }

        // DÉBUT DE TOUR du Moine — « If there are no monsters in your line of
        // sight at the start of your turn, recover all exhausted Elemental
        // Styles. » Idempotent, et sans effet dès qu'un créneau est entamé :
        // le menu appelle le même point, les deux doivent montrer la MÊME
        // disponibilité.
        $this->styles->recupererSiHorsDeVue($quete, $etat);

        // Même crochet de début de tour, pour les deux potions du Barbare dont
        // la carte dit « as long as there are monsters in sight » : les buffs
        // de durée `plus_de_monstre_en_vue` expirent quand la salle est nette,
        // et la rage guerrière RÉARME sa seconde attaque tant qu'elle ne l'est
        // pas. Même garde d'idempotence que le Moine, à l'intérieur.
        $this->sorts->rythmerBuffsDeVue($quete, $etat);

        // Créneau visé (doc 03 §28 : un déplacement + une action par tour) :
        // on refuse de rejouer un créneau déjà consommé ce tour. Réserve
        // arcanique (nœud magicien) : un SECOND sort par tour, au-delà du
        // créneau action normal — une seule fois par tour (bonus_sort_utilise).
        $creneau = self::creneauDeLOption($option);

        // MANŒUVRE DU COMBATTANT SEUL (lettre du livret, 2026-11-12) : pendant la manœuvre, son geste de fin
        // (« Passer / Terminer la manœuvre », la frappe à 2 dés) referme la MANŒUVRE, jamais l'activation — même
        // lorsque `creneauDeLOption()` y voit un tour (`'tour'`). Le créneau devient `manoeuvre`, qui ne marque rien.
        $enManoeuvre = (bool) $etat->manoeuvre_arene;

        if ($enManoeuvre && \App\Partie\Arene\ManoeuvreSolo::referme((string) ($option['type'] ?? ''))) {
            $creneau = 'manoeuvre';
        }

        // Second sort du tour : le nœud magicien *Réserve arcanique*, la
        // Baguette de Rappel (« cast two spells instead of one »), OU la
        // Potion of Magical Aptitude (Wizards of Morcar, doc 18 — buff de
        // potion lu par `aBuff()`). Les trois passent par le MÊME drapeau
        // `bonus_sort_utilise`, donc un magicien équipé qui boit la potion
        // n'obtient pas trois sorts — ils ne se cumulent pas.
        $bonusReserveArcanique = $creneau === 'action' && $etat->a_agi
            && ($option['type'] ?? null) === 'sort'
            && ! $etat->bonus_sort_utilise
            && ($this->talents->a($personnage, 'sort_supplementaire_par_tour')
                || $this->charges->pieceActive($personnage, 'second_sort_par_tour') !== null
                || $this->sorts->aBuff($personnage, MotsClesEquipement::SECOND_SORT_PAR_TOUR));

        if ($creneau === 'mouvement' && $etat->a_deplace) {
            throw ValidationException::withMessages(['personnage_id' => 'Tu t\'es déjà déplacé ce tour.']);
        }
        // Potion d'héroïsme (et toute seconde frappe en attente) : une seconde ATTAQUE au-delà du
        // créneau d'action. Les deux prédicats sont ceux du menu : `secondeFrappeEnAttente()` et
        // `estSecondeFrappe()` (quelles options peuvent être cette seconde frappe).
        $bonusHeroisme = $creneau === 'action'
            && self::estSecondeFrappe($option)
            && self::secondeFrappeEnAttente($etat);

        // SECONDE FRAPPE PERDUE PAR LE DÉPLACEMENT (décision de René, 2026-10-22) : lu AVANT le geste.
        // Appliqué après une résolution RÉUSSIE seulement, dans la transaction : un 422 ne fait rien perdre.
        $perdSecondeFrappe = $creneau === 'mouvement' && self::secondeFrappeEnAttente($etat);

        if ($creneau === 'action' && $etat->a_agi && ! $bonusReserveArcanique && ! $bonusHeroisme) {
            throw ValidationException::withMessages(['personnage_id' => 'Tu as déjà agi ce tour.']);
        }

        // Fenêtre des annonces automatiques OUVERTE : `TamponAnnonces::annoncer()` range
        // désormais dans le résultat (rendu par le fil en direct) au lieu de diffuser seul.
        app(TamponAnnonces::class)->ouvrir();

        try {
        $resultat = DB::transaction(function () use ($groupe, $quete, $personnage, $etat, $option, $parametres, $creneau, $bonusReserveArcanique, $bonusHeroisme, $perdSecondeFrappe, $enManoeuvre, $positionAvant) {
            $acteur = ['type' => 'personnage', 'id' => $personnage->id, 'nom' => $personnage->nom];

            // Endormi (Sommeil de Dread ou sort héros en tir ami) : le héros
            // saute son tour, réveillé uniquement par une attaque subie.
            if ($this->dread->herosSousCondition($personnage, 'Endormi')) {
                $payload = ['type' => 'heros_endormi', 'personnage' => $personnage->nom, 'action' => 'endormi'];
                Journal::ajouter($groupe, 'action', $payload, $acteur);
                $etat->update(['a_joue' => true]);

                // ⚠ Un maître endormi ne suspend pas ses sbires : ils sont
                // enrôlés, pas téléguidés. Son tour finit, ils jouent.
                $sbires = $this->sbiresApresLeTour($groupe, $quete, $personnage, $etat);

                if ($sbires !== null) {
                    $payload['tour_sbires'] = $sbires;
                }

                return $this->apresActionHeros($payload, $groupe, $quete);
            }

            // Commandé (Commandement de Dread) : le moteur joue à la place du héros.
            if ($this->dread->herosSousCondition($personnage, 'Commandé')) {
                // Sur le plateau seulement : un héros qui attend hors du plateau (mode classique) n'a pas de case.
                $allies = $quete->etatsPersonnages()
                    ->where('tombe', false)
                    ->whereNotNull('position_x')
                    ->with('personnage')
                    ->get()
                    ->filter(fn (EtatPersonnageQuete $e) => (int) $e->personnage_id !== (int) $personnage->id)
                    ->values();

                $payload = $this->dread->jouerHerosSousCommandement(
                    $groupe, $quete, $personnage, $etat, $allies,
                ) ?? ['type' => 'commandement_sans_effet', 'personnage' => $personnage->nom];

                $etat->update(['a_joue' => true]);

                $sbires = $this->sbiresApresLeTour($groupe, $quete, $personnage, $etat);

                if ($sbires !== null) {
                    $payload['tour_sbires'] = $sbires;
                }

                return $this->apresActionHeros($payload, $groupe, $quete);
            }

            // Possédé (*Possess*, High Mage — Wizards of Morcar) : « Zargon will
            // move this figure on its next turn. The affected figure may not
            // attack or cast spells. » Le moteur joue le déplacement à la place
            // du héros et lui prend le tour, comme pour le Commandement.
            if ($this->dread->herosSousCondition($personnage, 'Possédé')) {
                $payload = $this->dread->jouerHerosPossede($groupe, $quete, $personnage, $etat)
                    ?? ['type' => 'commandement_sans_effet', 'personnage' => $personnage->nom];

                $etat->update(['a_joue' => true, 'a_deplace' => true, 'a_agi' => true]);

                $sbires = $this->sbiresApresLeTour($groupe, $quete, $personnage, $etat);

                if ($sbires !== null) {
                    $payload['tour_sbires'] = $sbires;
                }

                return $this->apresActionHeros($payload, $groupe, $quete);
            }

            // Œil du mineur (nœud nain) : détection automatique des pièges
            // adjacents au début de chaque action du héros (doc 10 §3).
            if ($quete->carte !== null && $etat->position_x !== null) {
                $this->pieges->detecterAdjacents(
                    $groupe, $quete->carte, $personnage,
                    (int) $etat->position_x, (int) $etat->position_y,
                );

                // Potion de vision : même rythme que l'Œil du mineur — un
                // balayage par action —, mais sur toute la ligne de vue, et
                // pour les portes secrètes autant que pour les pièges.
                $this->balayerClairvoyance($groupe, $quete, $personnage, $etat);
            }

            $resultat = match ($option['type']) {
                'deplacement' => $this->resoudreDeplacement($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                'attaque' => $this->resoudreAttaque($groupe, $quete, $etat, $personnage, $option, $parametres, $acteur),
                \App\Partie\Arene\ManoeuvreSolo::TYPE_ATTAQUE => $this->resoudreAttaque($groupe, $quete, $etat, $personnage, $option, $parametres, $acteur),
                'attaque_balayee' => $this->resoudreAttaqueBalayee($groupe, $quete, $etat, $personnage, $option, $acteur),
                'style' => $this->resoudreStyle($groupe, $personnage, $etat, $option, $acteur),
                'rayon' => $this->resoudreRayon($groupe, $quete, $etat, $personnage, $option, $acteur),
                'degat_differe' => $this->resoudreDegatDiffere($groupe, $quete, $etat, $personnage, $option, $parametres, $acteur),
                'jet' => $this->resoudreJet($groupe, $quete, $personnage, $etat, $option, $acteur),
                'desamorcage' => $this->resoudreDesamorcage($groupe, $quete, $personnage, $etat, $option, $acteur),
                // Piège d'embrasement désamorcé en DÉFAUSSANT un sort d'Eau ou
                // Tempête (Magic Reference Chart, Wizards of Morcar) — geste
                // gratuit (`creneauOption()`), voir `resoudreDesarmerEmbrasement()`.
                'desarmer_embrasement' => $this->resoudreDesarmerEmbrasement($groupe, $quete, $personnage, $etat, $option, $acteur),
                'franchissement' => $this->resoudreFranchissement($groupe, $quete, $personnage, $etat, $option, $acteur, $parametres),
                // DESCENDRE DANS UNE FOSSE (René, 2026-11-07 ; First Light p. 9) — voir `resoudreDescenteFosse()`.
                'descente_fosse' => $this->resoudreDescenteFosse($groupe, $quete, $personnage, $etat, $option, $acteur),
                'saut_contrebas' => $this->resoudreSautContrebas($groupe, $quete, $personnage, $etat, $option, $acteur),
                'sort' => $this->resoudreSort($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                // SORT DE DREAD DU PORTEUR (Talisman du Savoir maudit, 2026-10-29) : le héros lance un sort du MJ. Action.
                'lancer_sort_dread' => $this->resoudreSortDreadPorteur($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                'parchemin' => $this->resoudreParchemin($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                'concentration' => $this->resoudreConcentration($groupe, $personnage, $etat, $option, $parametres, $acteur),
                'sacrifice_sort' => $this->resoudreSacrificePourSort($groupe, $personnage, $option, $parametres, $acteur),
                'soin_allie' => $this->resoudreSoinAllie($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                // HURLEMENT / MOT DE POUVOIR (lot A, 2026-10-23) : le monstre perd son prochain tour. Action.
                'saute_tour_monstre' => $this->resoudreSauteTourMonstre($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                // FLÈCHE TRAVERSANTE (lot A, 2026-10-23) : un tir qui frappe chaque ennemi de la ligne. Action.
                'tir_traversant' => $this->resoudreTirTraversant($groupe, $quete, $personnage, $etat, $option, $acteur),
                'liberer_entraves' => $this->resoudreLiberationEntraves($groupe, $quete, $personnage, $option, $parametres, $acteur),
                'attaquer_liens' => $this->resoudreAttaqueLiens($groupe, $quete, $personnage, $option, $parametres, $acteur),
                'detacher_rejetons' => $this->resoudreDetacherRejetons($groupe, $quete, $etat, $option, $parametres, $acteur),
                'relever' => $this->resoudreRelever($groupe, $quete, $personnage, $etat, $option, $acteur),
                // MISSION « SECOURIR » (chantier 3b, 2026-10-04) : un héros au
                // contact d'un captif NON ENCORE libéré le libère — il devient
                // un allié `'actif'` contrôlé par CE héros (chantier 3a).
                'liberer_captif' => $this->resoudreLibererCaptif($groupe, $quete, $personnage, $option, $parametres, $acteur),
                'ouvrir_porte' => $this->resoudreOuvrirPorte($groupe, $quete, $personnage, $etat, $option, $acteur),
                'forcer_porte_pierre' => $this->resoudreForcerPortePierre($groupe, $quete, $personnage, $etat, $option, $acteur),
                'forcer_porte_condition' => $this->resoudreForcerPorte($groupe, $quete, $personnage, $etat, $option, $acteur, MoteurPortes::VERROU_CONDITION),
                'forcer_grille' => $this->resoudreForcerPorte($groupe, $quete, $personnage, $etat, $option, $acteur, MoteurPortes::VERROU_GRILLE),
                'oracle_salle' => $this->resoudreOracleSalle($groupe, $quete, $personnage, $etat, $option, $acteur),
                'lacher_souris' => $this->resoudreLacherSouris($groupe, $quete, $personnage, $etat, $option, $acteur),
                'actionner_levier' => $this->resoudreActionnerLevier($groupe, $quete, $etat, $option, $acteur),
                'poussee' => $this->resoudrePoussee($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                'fouille_tresor' => $this->resoudreFouilleTresor($groupe, $quete, $personnage, $etat, $option, $acteur),
                // TRÉSOR CACHÉ (lot B) : la même fouille de salle, deux cartes et la meilleure gardée — même méthode.
                'fouille_tresor_cache' => $this->resoudreFouilleTresor($groupe, $quete, $personnage, $etat, $option, $acteur),
                'fouille_mobilier' => $this->resoudreFouilleMobilier($groupe, $quete, $personnage, $etat, $option, $acteur),
                // TUNNELIER (nain·Mine, lot B) : l'effet du sort Traverser la Pierre, pour ce tour.
                'tunnelier' => $this->resoudreTunnelier($groupe, $personnage, $etat, $option, $acteur),
                // MÉMOIRE PARFAITE (magicien·Érudition, lot B) : un geste libre, hors de tout créneau.
                'memoire_parfaite' => $this->resoudreMemoireParfaite($groupe, $personnage, $etat, $option, $parametres, $acteur),
                // MARE (Jungles of Delthrak p. 4) : la fouille de trésor, mais le
                // gain est 1 PV de Body plutôt qu'une carte du deck.
                'boire_mare' => $this->resoudreBoireALaMare($groupe, $quete, $personnage, $etat, $option, $acteur),
                // CHEMINÉE (First Light, FL-Q p. 7) : la même fouille, un autre gain —
                // 1 PV de Body, sans carte. Lecture unique : `MoteurCheminee`.
                'soin_cheminee' => $this->resoudreSoinCheminee($groupe, $quete, $personnage, $etat, $option, $acteur),
                // PLANQUE (mode classique, lot E2, F6646 p. 7) : le dé rouge, puis sa répartition. `Classique\Planque`.
                'soin_planque' => $this->resoudreSoinPlanque($groupe, $quete, $personnage, $etat, $option, $acteur),
                'repartir_planque' => $this->resoudreRepartirPlanque($groupe, $quete, $personnage, $option, $parametres, $acteur),
                // PORTE QU'ON FRAPPE (mode classique, lot E2, F6646 q. 3) : `Classique\PortesSpeciales::frapper()`.
                'frapper_porte' => $this->resoudreFrapperPorte($groupe, $quete, $personnage, $etat, $option, $acteur),
                // RÉCEPTACLE (mode classique, lot E2, F9528 q. 8) : `Classique\ReceptacleObjets::jeter()`.
                'jeter_objet_quete' => $this->resoudreJeterObjetQuete($groupe, $quete, $personnage, $etat, $option, $acteur),
                // MARCHÉ SOUTERRAIN EN QUÊTE (mode classique, lot E2, F6646 p. 2) : `Classique\MarcheSouterrain`.
                'ouvrir_etal', 'fermer_etal', 'acheter_etal', 'vendre_etal' => $this->resoudreEtal($groupe, $quete, $personnage, $etat, $option, $acteur),
                'sortie' => $this->resoudreQuitterDonjon($groupe, $quete, $etat, $option, $acteur),
                // SORTIE CASE PAR CASE (mode classique) : le héros quitte le donjon, par l'escalier ou la porte de sortie.
                'sortie_en_personne' => $this->resoudreSortieEnPersonne($groupe, $quete, $personnage, $etat, $option, $acteur),
                // HORS PLATEAU (mode classique, René 2026-11-16) : le héros qui attend devant la porte d'entrée y entre.
                'entree_donjon' => $this->resoudreEntreeDonjon($groupe, $quete, $personnage, $etat, $option, $acteur),
                // MODE HEROIC (lot H1b) : ramasser les affaires d'un mort, dans sa salle ou son couloir. Geste libre.
                'ramasser_depouille' => $this->resoudreRamasserDepouille($groupe, $quete, $personnage, $etat, $option, $acteur),
                // LES OFFRES (mode classique, lot K6) : accepter le choix qu'une note a déclaré. Geste libre.
                'offre' => $this->resoudreOffre($groupe, $quete, $personnage, $option, $acteur),
                'geste_de_quete' => $this->resoudreGesteDeQuete($groupe, $quete, $personnage, $etat, $option, $acteur),
                'rappel_figure' => $this->resoudreRappelFigure($groupe, $quete, $personnage, $etat, $option, $acteur),
                'recherche_captif' => $this->resoudreRechercheCaptif($groupe, $quete, $personnage, $etat, $acteur),
                'insubstantiel' => $this->resoudreInsubstantiel($groupe, $quete, $personnage, $etat, $option, $acteur),
                'toucher_mur_illusoire' => $this->resoudreMurIllusoire($groupe, $quete, $personnage, $etat, $option, $acteur),
                'sortir_labyrinthe' => $this->resoudreSortieLabyrinthe($groupe, $quete, $personnage, $etat, $option, $acteur),
                'garder_carte' => $this->resoudreCarteGardee($groupe, $quete, $personnage, $etat, $option, $acteur),
                'traverser_portail' => $this->resoudreTraversePortail($groupe, $quete, $personnage, $etat, $option, $acteur),
                'fouille_marqueur' => $this->resoudreFouilleMarqueur($groupe, $quete, $personnage, $etat, $option, $acteur),
                'reprendre_objet' => $this->resoudreReprendreObjet($groupe, $quete, $personnage, $etat, $option, $acteur),
                'passage_d_un_pas' => $this->resoudrePassageDUnPas($groupe, $quete, $personnage, $etat, $option, $acteur),
                'bataille_diriger' => $this->journaliserBataille($groupe, app(\App\Partie\Classique\Bataille::class)->diriger($quete, $personnage, (int) ($option['parametres']['instance_id'] ?? 0)), $acteur),
                'bataille_coup' => $this->journaliserBataille($groupe, app(\App\Partie\Classique\Bataille::class)->frapper($groupe, $quete, $personnage, $etat, (int) ($option['parametres']['cible_id'] ?? -1)), $acteur),
                // DÉGUISEMENT (mode classique, lot K6) : rendre son jeton, de soi-même. Geste libre.
                'retirer_deguisement' => $this->resoudreRetirerDeguisement($groupe, $personnage, $etat, $acteur),
                // GLYPHES (mode classique, lot K6) : détruire un glyphe découvert — parchemin ou cheminée. Geste libre.
                'detruire_glyphe' => $this->resoudreDetruireGlyphe($groupe, $quete, $personnage, $etat, $option, $acteur),
                // QUÊTE DOUBLE (lot K5p) : emprunter le passage vers l'autre moitié — l'action, comme la sortie.
                'passage_double' => $this->resoudrePassageDouble($groupe, $quete, $personnage, $etat, $acteur),
                // MODE CLASSIQUE (lot K5k) : prendre la charge, sur sa case ou au contact. Geste libre.
                'prendre_charge' => $this->resoudrePrendreCharge($groupe, $quete, $personnage, $etat, $acteur),
                'retraite' => $this->resoudreRetraite($groupe, $option, $acteur),
                'equiper' => $this->resoudreEquipement($groupe, $personnage, $option, $parametres, $acteur, equiper: true),
                'desequiper' => $this->resoudreEquipement($groupe, $personnage, $option, $parametres, $acteur, equiper: false),
                'echanger' => $this->resoudreEchange($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                'jeter' => $this->resoudreJeter($groupe, $personnage, $option, $parametres, $acteur),
                'objet', 'objet_libre' => $this->resoudreUsageObjet($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                // MUR DE GLACE (Ice Wall, plan glace phase 2) : attaquer une
                // case de `carte.grille['glace']` adjacente, proposée par
                // `MenuMoteur`. `MoteurDread::endommagerMurDeGlace()` existait
                // déjà, publique et testée directement, sans le moindre geste
                // de héros pour l'atteindre — dette nommée par l'agent qui l'a
                // écrite, soldée ici.
                'briser_glace' => $this->resoudreBriserGlace($groupe, $quete, $personnage, $option, $acteur),
                // MOBILIER ATTAQUABLE (PV + défense, 2026-10-04) : la pièce se
                // frappe au combat jusqu'à épuiser ses PV, comme un monstre —
                // voir `MenuMoteur` (option `attaquer_mobilier_{index}`).
                'attaquer_mobilier' => $this->resoudreAttaqueMobilier($groupe, $quete, $personnage, $option, $acteur),
                // BRUME DE LA MORT (2026-10-23) : seule la Lame des Esprits la détruit ; une arme ordinaire ne lui fait rien.
                // Voir `MenuMoteur` (option `frapper_danger_{index}`) et `MoteurDanger::frapperAvecArme()`.
                'frapper_danger' => $this->resoudreFrapperDanger($groupe, $quete, $personnage, $option, $acteur),
                // COCON (Jungles of Delthrak p. 4) : une action, aucun jet.
                'detruire_par_action' => $this->resoudreDestructionParAction($groupe, $quete, $personnage, $etat, $option, $acteur),
                // CHUTE DE BLOCS (livret p. 14) : le SEUL choix qu'un héros
                // debout sur le bloc peut encore faire — voir
                // `MenuMoteur::generer()`, qui n'offre plus que cette option
                // tant que `etat_personnage_quete.piege_a_ecarter` est posé.
                's_ecarter_du_bloc' => $this->resoudreEcartDuBloc($groupe, $etat, $option, $parametres, $acteur),
                // VENTS DE COULOIR (lot H des restes, 2026-10-29) : la poussée choisie après un bouclier — voir `resoudrePousserVent()`.
                'pousser_vent' => $this->resoudrePousserVent($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                // SABLES MOUVANTS (F7539 p. 29) : le saut, la défausse forcée, la sortie — voir
                // `MoteurSables`. Le menu d'un héros enlisé n'offre que les deux dernières.
                'saut_sables' => $this->resoudreSautSables($groupe, $quete, $personnage, $etat, $option, $acteur),
                'defausse_sables' => $this->resoudreDefausseSables($groupe, $personnage, $etat, $option, $parametres, $acteur),
                // ANNEAU DE SORT (René, 2026-11-05) : la déclaration du premier tour, gratuite — voir `MoteurAnneauDeSort`.
                MoteurAnneauDeSort::TYPE => app(MoteurAnneauDeSort::class)->declarer(
                    $groupe, $personnage, $etat, $this->entreeChoisie($option, $parametres, 'sorts'), $acteur,
                ),
                'sortie_sables' => $this->resoudreSortieSables($groupe, $quete, $personnage, $etat, $option, $acteur),
                // FOSSE LONGUE (p. 6) : se hisser hors du trou, un dé rouge. Le saut par le bout passe par `franchissement`.
                'sortie_fosse' => $this->fosse()->resoudreSortie($groupe, $quete, $personnage, $etat, $option, $acteur),
                // TROPHÉES D'ARÈNE (lot T4) : la potion de la réserve, l'élan (n'importe quelle tuile → +2 cases).
                'trophee_potion' => $this->resoudreTropheePotion($groupe, $quete, $personnage, $option, $acteur),
                'trophee_elan' => $this->resoudreTropheeElan($groupe, $quete, $personnage, $etat, $option, $parametres, $acteur),
                default => $this->resoudreNarratif($groupe, $option, $acteur),
            };

            // SECONDE FRAPPE PERDUE PAR LE DÉPLACEMENT (décision de René, 2026-10-22) : le geste a
            // RÉUSSI (une exception l'aurait quitté plus haut). Avant `marquerCreneau()`, pour que la
            // gorgée ne soit plus « non utilisée » à la fin du tour : elle est perdue au geste, et annoncée.
            if ($perdSecondeFrappe) {
                $this->perdreSecondeFrappeParDeplacement($groupe, $etat, $personnage);
            }

            // LE MÉTÉORE de Qwindrak : les attaques et les sorts de CETTE action sont résolus, et la figure est
            // (ou n'est plus) en jeu. Il part maintenant, DANS la transaction : une action refusée l'emporte avec elle.
            $meteores = $this->resoudreMeteoresDus($groupe, $quete);

            if ($meteores !== []) {
                $resultat['meteores'] = $meteores;
            }

            // La quête vient d'être GAGNÉE sur le coup (élément-objectif détruit) :
            // ni créneau à consommer, ni fin de round — voir `gagnerParDestruction()`.
            if (! empty($resultat['objectif_detruit'])) {
                return $resultat;
            }

            // SORTIE PAR L'ESCALIER : le héros n'est plus dans le donjon — sa ligne d'état n'existe plus. On rend la
            // main ICI, avant tout ce qui écrit encore dessus (créneau, fin de tour). Quête terminée (il était le
            // dernier debout) : le résultat la porte déjà. Sinon le tour continue pour les autres.
            if (! empty($resultat['sorti'])) {
                return isset($resultat['quete']) ? $resultat : $this->apresActionHeros($resultat, $groupe, $quete);
            }

            if ($bonusReserveArcanique) {
                $resultat['bonus_reserve_arcanique'] = true;
            }

            // GLACE GLISSANTE / GLISSIÈRE DE GLACE : « fin de tour immédiate »
            // (doc 18 §4) — le créneau visé par l'option (mouvement) est
            // remplacé par `tour`, qui rejoue toute la cérémonie de fin de
            // tour (rejetons, poison/terrain, roche mortelle, buffs `ce_tour`)
            // plutôt que de poser `a_joue` en douce. Lu APRÈS la résolution :
            // `tronquerSurGlace()` (appelée depuis `resoudreDeplacement()`,
            // ci-dessus dans ce `match`) vient de remplir `$evenementGlace`.
            //
            // ⚠ MÊME BASCULE pour un PIÈGE DE SOL qui vient de se déclencher
            // (`$this->finTourPiegeSol`, voir son docblock) : « their turn
            // immediately ends » (livret p. 14) sous les trois pièges de sol,
            // et c'est le SEUL et MÊME point de passage qui ferme un tour
            // avant que les deux créneaux ne soient consommés.
            $finDeTour = ($this->evenementGlace['fin_tour'] ?? false) || $this->finTourPiegeSol || $this->finTourSables
                || $this->finTourPorteForcee
                // LOT E2 : une règle de livret jouée PENDANT l'action (Spawnling, pont de corde) — « their turn immediately ends ».
                || \App\Partie\Classique\FinDeTourForcee::demandee($etat->fresh());

            // MANŒUVRE (lettre du livret, 2026-11-12) : pendant une manœuvre, ce qui finirait le tour (glace, piège de sol,
            // sables, porte forcée) ne finit que la MANŒUVRE — l'activation n'est pas jouée. Une règle qui force le héros
            // (enlisé, chute de blocs, vent de couloir) la referme aussi : son menu forcé ne se joue pas dans une manœuvre,
            // et le menu normal le montrera à la place.
            if ($enManoeuvre) {
                // Un héros qui TOMBE pendant sa manœuvre la finit aussi : il n'a plus la main, et le round doit continuer
                // (sans quoi le groupe resterait muet).
                $frais = $etat->fresh();
                $creneauEffectif = ($creneau === 'manoeuvre' || $finDeTour || $frais->tombe
                    || \App\Partie\Arene\ManoeuvreSolo::forceUnGeste($frais))
                    ? 'manoeuvre' : $creneau;
            } else {
                $creneauEffectif = $finDeTour ? 'tour' : $creneau;
            }

            // Consomme le créneau (mouvement/action) ; le tour ne se termine
            // que quand les DEUX créneaux sont faits, ou via une action terminante.
            $avantJoue = (bool) $etat->a_joue;
            $this->marquerCreneau($etat, $creneauEffectif, $bonusReserveArcanique, $bonusHeroisme);

            // MANŒUVRE : la main se rend ICI, le geste de fin étant résolu (`fermer()`, colonne seule). `true` seulement
            // si une manœuvre vient de se refermer — l'adversaire ne répond alors pas par sa propre activation.
            $fermeeALInstant = $creneauEffectif === 'manoeuvre'
                && app(\App\Partie\Arene\ManoeuvreSolo::class)->fermer($quete);

            // GORE (Minotaure, Wizards of Morcar) : « in addition to their own
            // turn, a minotaur may immediately roll 2 Attack dice against a hero
            // who ENDS THEIR TURN in one of the 10 spaces surrounding it ».
            // `marquerCreneau()` est le point de passage unique qui ferme le tour
            // d'un héros — le coup se joue donc ici, et nulle part ailleurs.
            if (! $avantJoue && $etat->fresh()?->a_joue) {
                $corne = $this->coupsDeCorne($groupe, $quete, $personnage, $etat->fresh());

                if ($corne !== []) {
                    $resultat['coups_de_corne'] = $corne;
                }

                // SALLE DANGEREUSE, moment « fin de tour » (la fournaise, Spirit Queen's Torment q. 13 note A) : « a hero
                // ending their turn in this room must roll 1 combat die ». Même point de passage que le coup de corne, et
                // seul : le tour du héros vient de se fermer ici. Annoncé par le tampon générique (`annonces_automatiques`).
                $this->salleDangereuseFrappe($groupe, $quete, $personnage, $etat->fresh(), MotsClesMobilier::MOMENT_FIN_TOUR);

                // NOTE DE QUÊTE (lot E1) : « if a hero ends their turn in this room » — le même instant, et nul autre.
                $finDeTour = $etat->fresh();
                if ($quete->estConstruite() && $finDeTour !== null && ! $finDeTour->tombe && $finDeTour->position_x !== null) {
                    app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::FIN_DE_TOUR, [
                        'case' => ['x' => (int) $finDeTour->position_x, 'y' => (int) $finDeTour->position_y],
                        'salle' => $this->salleA($quete, (int) $finDeTour->position_x, (int) $finDeTour->position_y),
                    ], $personnage);
                }

                // SILENCING SNARE (Deathspinner, F9907 p. 17) : « may cast Channel Dread at will on
                // any hero that ENDS THEIR TURN within her line of sight (no action required) » —
                // le même instant que le coup de corne, et nul autre : le tour du héros vient de
                // se fermer ici (`marquerCreneau()`).
                $filets = app(AdversairesDelthrak::class)->filetsSilencieux($groupe, $quete, $personnage, $etat->fresh());

                if ($filets !== []) {
                    $resultat['filets_silencieux'] = $filets;
                }
            }

            // *Baguette d'Os* : « à la suite du tour du joueur » (René,
            // 2026-09-04). Le tour vient peut-être de se terminer — c'est là,
            // et seulement là, que les sbires enrôlés jouent.
            $sbires = $this->sbiresApresLeTour($groupe, $quete, $personnage, $etat);

            if ($sbires !== null) {
                $resultat['tour_sbires'] = $sbires;
            }

            // Hook post-combat : portes à verrou « monstres_vaincus » qui
            // s'ouvrent quand leur(s) gardien(s) tombe(nt) (doc 14 §3.3).
            $this->revelerDerriere($groupe, $quete, $this->portes->ouvrirParMonstresVaincus($groupe, $quete));

            // Entrée dans une salle encore inexplorée (déplacement classique OU
            // Traverser la Pierre) → description de la nouvelle salle par le MJ.
            $this->decouvrirSalle($groupe, $quete, $etat, $personnage);

            // NOTES DE QUÊTE (mode classique, D2) : les cases que cette action a fait fouler, et la salle où elle a
            // fait entrer. Au même crochet que la découverte de salle — tout ce qui déplace un héros y passe.
            $this->signalerEntrees($quete, $personnage, $positionAvant, $etat->fresh(), $resultat);

            // LE BROUILLARD DES COULOIRS (mode classique, 2026-11-17) : ce que les héros VOIENT maintenant, après le pas,
            // la porte ouverte, la téléportation. Une quête RPG ou d'arène n'y fait rien (`CouloirsVus`).
            app(\App\Partie\Classique\CouloirsVus::class)->mettreAJour($quete->fresh());

            // DREAD SKULL : « As soon as a hero sees a Dread Skull, place it on the board » —
            // ce que l'action vient de MONTRER (une porte ouverte, un sort de vision) paraît ici,
            // depuis la case de chaque héros debout. La marche, elle, l'a déjà fait case par case
            // (`resoudreDeplacement()`) : une figure déjà paraissante n'est plus cachée.
            $apparitions = $this->apparitionsDesHerosDebout($groupe, $quete, $personnage);

            if ($apparitions !== []) {
                $resultat['apparitions'] = [...(array) ($resultat['apparitions'] ?? []), ...$apparitions];
            }

            // Fin du COMBAT (plus aucun monstre engagé) — distincte de la fin de
            // quête : il peut rester des dormants derrière des portes closes.
            $this->verifierFinDuCombat($quete);

            // LE CAPTIF CACHÉ (lot E2, Spirit Queen q. 5) : tombé avant d'être identifié, la quête est perdue si l'auteur l'écrit.
            $this->echouerSiCaptifCacheTombe($groupe, $quete);

            // ⚠ Le donjon nettoyé ne court-circuite PLUS la fin de round : le
            // round se boucle d'abord, le drapeau se pose ensuite. Voir
            // `ouvrirNouveauTour()` — c'était un gel silencieux et définitif.
            //
            // Tous les héros ont joué (ou sont tombés) ET tous les alliés
            // qu'ils contrôlent aussi (chantier 3a, 2026-10-04 : un allié joue
            // DANS le tour de son héros, jamais une phase à part) → phase des
            // monstres (C2). `acteurActif()` est le MÊME point de passage que
            // celui qui décide, côté menu, à qui revient la main : un héros
            // dont l'allié n'a pas encore joué compte encore comme « en
            // attente », sans quoi la phase des monstres s'ouvrirait avant que
            // ce second menu n'ait jamais été proposé.
            if ($groupe->estEnTournoi()) {
                $fini = $etat->fresh();

                // L'ACTIVATION vient-elle de finir DANS ce geste ? Une manœuvre jouée après une activation déjà jouée (lettre
                // du livret, 2026-11-12) trouve `a_joue` déjà levé : ce n'est pas une nouvelle fin — seule la transition compte.
                $activationFinie = ! $avantJoue && (bool) $fini->a_joue;

                // TROPHÉE (lot T4) : on ramasse en FINISSANT son activation sur la case, sans action — et en finissant sa
                // MANŒUVRE (lettre du livret, 2026-11-12), comme la marche de la figure seule du Defender.
                if (! $fini->tombe && ($activationFinie || $fermeeALInstant)) {
                    app(\App\Partie\Arene\TropheesArene::class)->ramasserHeros($groupe, $quete, $personnage, $fini);
                }

                // ARÈNE (lot T2) : le Defender répond à la FIN de l'activation. Une manœuvre qui se referme ne répond pas par
                // sa propre activation (« after each opponent's TURN ») : elle relance seulement le Defender, si la main n'est
                // plus à personne (ou si le héros est tombé en la jouant) — sans quoi le round ne se rouvrirait jamais.
                if ($activationFinie || ($fermeeALInstant && ($fini->a_joue || $fini->tombe))) {
                    $resultat = $this->relaisArene($resultat, $groupe, $quete, $fermeeALInstant);
                }
            } elseif (app(OrdreDuTour::class)->acteurActif($groupe) === null) {
                $resultat = $this->jouerFinDeRound($resultat, $groupe, $quete);
                $this->verifierFinDuCombat($quete); // les alliés ont pu achever le dernier
            }

            // LA VUE, AU MOMENT OÙ ELLE SE VIDE (2026-10-17) : après l'action ET la phase des
            // monstres (qui ont pu tuer ou déplacer une figure), pour TOUS les héros — un
            // compagnon qui a déjà joué gardait sinon son Courage jusqu'au round suivant.
            // Voir `MoteurSorts::rompreBuffsDeVuePour()`.
            $this->sorts->rompreBuffsDeVue($quete);

            // Fin de quête : plus aucun monstre actif → le donjon est nettoyé,
            // mais la quête reste ouverte (fouille, portes, puis vote de sortie).
            if (! $quete->instancesMonstres()->where('etat', 'actif')->exists()) {
                return $this->donjonNettoye($resultat, $quete);
            }

            return $resultat;
        });
        } catch (JetEnAttente $attente) {
            // ⚠ HORS de la transaction : elle a été ANNULÉE — aucun dégât, aucune
            // mort, aucun butin n'a été écrit. On dépose l'offre avec l'action à
            // rejouer, et on rend une réponse « suspendue » que `ExecutionChoix`
            // n'accompagne d'aucune narration ni d'aucun menu.
            app(TamponAnnonces::class)->vider();
            $this->meteoresDus = []; // l'action est rejouée : ses météores aussi, à la réponse

            return $this->suspendreAction($groupe, $personnage, $option, $parametres, $attente);
        } catch (\Throwable $e) {
            // Une résolution refusée ne laisse pas la fenêtre ouverte : les annonces
            // d'un menu qui s'ouvre plus tard se perdraient dans un tampon que personne ne vide.
            app(TamponAnnonces::class)->vider();
            $this->meteoresDus = []; // une résolution refusée ne laisse aucun météore en attente

            throw $e;
        }

        // Un talent qui s'active tout seul se VOIT (2026-09-25) : point de
        // vidage UNIQUE du collecteur, après la transaction — elle a joué
        // l'action du héros ET la phase des monstres qui a pu suivre dans le
        // MÊME appel. `talents_declenches` nourrit le popup (table + manette)
        // via `JournalCombat`, qui le lit sur CE résultat.
        $declenches = $this->annonces->vider();

        if ($declenches !== []) {
            $resultat['talents_declenches'] = $declenches;
        }

        // Charges dépensées (flèches, jetons de l'Orbe, Anneau de Feu…) : même
        // vidage unique, pour que le fil dise ce qu'il reste — ou que l'objet
        // s'est brisé, ce que seul l'historique savait.
        $charges = app(TamponCharges::class)->vider();

        if ($charges !== []) {
            $resultat['charges_depensees'] = $charges;
        }

        // Faveurs déclenchées pendant la résolution (Peacekeeper, App\Partie\
        // TamponFaveurs) : même vidage unique, rendu par `JournalCombat` pour le
        // fil en direct — une récompense versée au milieu d'une frappe se dit au
        // moment où elle tombe, pas seulement à la reconnexion.
        $faveurs = app(TamponFaveurs::class)->vider();

        if ($faveurs !== []) {
            $resultat['faveurs_declenchees'] = $faveurs;
        }

        // Effets automatiques qu'aucune action ne retourne (objet volé perdu de
        // vue, détection d'un piège ou d'un passage en chemin) : le tampon
        // GÉNÉRIQUE, rendu par `JournalCombat::depuisResultat()` comme une action.
        $annoncesAuto = app(TamponAnnonces::class)->vider();

        if ($annoncesAuto !== []) {
            $resultat['annonces_automatiques'] = $annoncesAuto;
        }

        // Toute mutation d'état → journal (fait au fil de l'eau) puis broadcast.
        // Animation case-par-case (table, E4) : les trajets de figurines partent
        // DANS le message d'état — un seul message, donc un ordre garanti, là où
        // deux workers pouvaient publier l'état avant l'animation séparée.
        broadcast(new EtatGroupeDiffuse(
            $groupe, $this->etatGroupe->payload($groupe->fresh()), $this->mouvementsAnime,
        ));

        return $resultat;
    }

    /**
     * Ordre d'initiative figé (C1) : seul le prochain héros debout n'ayant
     * pas joué peut agir.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $etats
     */
    private function verifierInitiative(Groupe $groupe, Quete $quete, Personnage $personnage, Collection $etats): void
    {
        // Même règle que la proposition du menu et que le jet de déplacement :
        // `OrdreDuTour`, point de passage unique depuis le 2026-09-16.
        $ordre = app(OrdreDuTour::class);

        if ($ordre->acteurActif($groupe, $etats) === null) {
            throw ValidationException::withMessages(['personnage_id' => 'Aucun héros en attente ce tour.']);
        }

        // `estSonTour()` : en arène, tout héros qui a la main peut agir (activation alternée, lot T2).
        if (! $ordre->estSonTour($groupe, (int) $personnage->id, $etats)) {
            throw ValidationException::withMessages([
                'personnage_id' => 'Ce n\'est pas le tour de ce héros (ordre d\'initiative figé pour la quête).',
            ]);
        }
    }

    /**
     * LA grille sur laquelle CE héros marche — point de passage unique de la
     * question (2026-09-17). La résolution d'un déplacement et l'APERÇU de
     * trajet que la manette affiche avant de valider
     * (`POST deplacement/apercu`) doivent parcourir exactement la même : un
     * aperçu calculé sur une autre grille montrerait une route que le héros ne
     * prendra pas, donc d'autres pièges — et le trajet, lui, déclenche
     * (`MoteurPieges::controlerChemin()` contrôle case par case).
     *
     *  - `franchitAllies` : « on peut traverser la case d'un autre héros, pas
     *    s'y arrêter » (LR p. 12, doc 16 §5). La règle était ÉCRITE dans la doc
     *    depuis le portage des livrets et le moteur ne l'appliquait pas : deux
     *    héros dans un couloir se bloquaient mutuellement.
     *  - Traverser la Pierre : la roche et les portes closes s'ouvrent.
     *  - MOBILITÉ DE COMBAT (Rogue) : « You may move UNSEEN through spaces
     *    occupied by monsters. » Les FIGURES cessent de barrer — et elles
     *    seules : la carte parle des cases OCCUPÉES, ni du mobilier ni de la
     *    pierre. ⚠ Ce chemin appelait `Grille::autoriserFranchissement()`, le
     *    mode AGILE des monstres (Jungles of Delthrak : « ignore le terrain
     *    gênant, le mobilier et les héros »), et le commentaire d'alors le
     *    revendiquait (« exactement `agile` côté héros »). Le mobilier et le
     *    terrain bloquant s'effaçaient donc aussi : le Rogue traversait les
     *    tables (René, 2026-09-17). « Parfois », parce qu'il fallait que le
     *    PLUS COURT chemin passe par le meuble.
     *  - VOILE DE BRUME emprunte le même chemin depuis le 2026-09-02 : sa carte
     *    porte MOT POUR MOT la phrase de celle du Rogue — un seul mode de
     *    déplacement, pas deux copies. `MoteurSorts::mobiliteCombatDisponible()`
     *    est le SEUL point de passage de cette question (`EtatGroupe`,
     *    `MenuMoteur::peutSeDeplacer()` et ce résolveur la relisent).
     */
    public function grilleDeplacement(Quete $quete, Personnage $personnage): Grille
    {
        // Déplacé dans `DeplacementHeros` (2026-10-10) : le menu publie désormais
        // les cases atteignables, et il doit les calculer avec CETTE grille-ci.
        return $this->deplacement->grille($quete, $personnage);
    }

    /**
     * APERÇU du trajet (René, 2026-09-17 : « que la figure utilise le vrai
     * chemin ») — `POST deplacement/apercu`, AVANT que le joueur ne valide.
     *
     * ⚠ Le trajet n'est pas décoratif : `MoteurPieges::controlerChemin()`
     * contrôle les pièges CASE PAR CASE dessus. Le joueur ne désignait pourtant
     * qu'une destination et découvrait la route à l'animation — deux routes de
     * même coût n'exposent pas aux mêmes pièges.
     *
     * ⚠ Le chemin est calculé ici, par le RÉSOLVEUR, sur la grille de
     * `grilleDeplacement()` — la même que celle qu'il parcourra. Un BFS refait
     * en JS aurait pu désigner une AUTRE route de coût égal : ce serait la
     * sixième dérive de miroir de la famille (docs/regles/front-manette-et-table.md).
     *
     * ⚠ Cet aperçu ne RÉVÈLE rien : `pieges` ne rend que ceux déjà publiés dans
     * `EtatGroupe.carte.pieges` (détecté / désarmé / déclenché). Les pièges
     * cachés, les chausse-trappes et les racines qui tronqueraient la course
     * n'y figurent pas — sans quoi l'aperçu serait un détecteur gratuit. C'est
     * aussi pourquoi il ne rejoue NI les troncatures NI `controlerChemin()` :
     * un trajet écourté à l'écran dirait « il y a quelque chose ici ».
     *
     * @return array{atteignable: bool, raison: ?string, chemin: list<array{x: int, y: int}>, cout: int, restant: int, restant_apres: int, enlise_sol: bool, bonus_courant: int, pieges: list<array{x: int, y: int, nom: string, etat: string}>, traverse_roche: bool}
     */
    public function apercuDeplacement(Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, int $x, int $y): array
    {
        $vide = ['chemin' => [], 'cout' => 0, 'pieges' => [], 'traverse_roche' => false, 'enlise_sol' => false, 'bonus_courant' => 0];

        // LE SOCLE (Q1 du mode classique, 2026-11-17) : le même que le menu, `Groupe::socleDeDeplacement()`.
        $socle = $quete->groupe->socleDeDeplacement($personnage);
        $base = $socle['base'] + $this->equipement->bonusDeplacementActif($personnage, $quete);
        $totalTour = $etat->deplacement_tour ?? $base;
        ['restant' => $restant] = $this->pointsDeplacement($personnage, $etat, $totalTour, consommer: false);

        if ($this->sorts->deplacementInterdit($personnage)) {
            return [...$vide, 'atteignable' => false, 'raison' => 'Impossible de bouger : tu es immobilisé.',
                'restant' => $restant, 'restant_apres' => $restant];
        }

        if (DeplacementHeros::bloqueParSolMeuble($etat)) {
            return [...$vide, 'atteignable' => false,
                'raison' => 'Enlisé dans le sol meuble : le dé de déplacement de ce tour est impair, tu ne bouges pas.',
                'restant' => $restant, 'restant_apres' => $restant];
        }

        $grille = $this->grilleDeplacement($quete, $personnage);
        $chemin = $this->deplacement->chemin($quete, $personnage, $grille, (int) $etat->position_x, (int) $etat->position_y, $x, $y, $restant);

        if ($chemin === null || $chemin === []) {
            return [...$vide, 'atteignable' => false, 'raison' => 'Destination inaccessible (mur, case occupée ou sur place).',
                'restant' => $restant, 'restant_apres' => $restant];
        }

        // Figure, meuble, mare, brasier, fumée : on les traverse, on ne s'y arrête
        // pas — l'aperçu le dit avant que le joueur ne valide, sinon il verrait un
        // trajet que le résolveur refuserait ensuite. `refusArret()` est LE point
        // de passage de la question (aperçu, résolution et destinations publiées).
        $refus = $this->deplacement->refusArret($quete, $this->deplacement->grilleReelle($quete, $personnage), $x, $y);

        if ($refus !== null) {
            return [...$vide, 'atteignable' => false, 'raison' => $refus,
                'restant' => $restant, 'restant_apres' => $restant];
        }

        // ⚠ COÛT, pas nombre de cases (doc 18 §4, Rivière Gelée) — même lecture
        // que la résolution, sinon l'aperçu annoncerait un trajet payable que le
        // choix refuserait ensuite.
        $cout = $grille->coutChemin($chemin);
        // COURANT PORTEUR (lot H des restes, 2026-10-29) : le trajet gagne ce qu'il traverse de courant porteur, pris une fois.
        $gain = $grille->gainDuTrajet((int) $etat->position_x, (int) $etat->position_y, $chemin);
        $trop = $cout > $restant + $gain;

        return [
            'atteignable' => ! $trop,
            'raison' => $trop ? "Destination hors de portée : {$cout} points de déplacement pour {$restant} restants." : null,
            'chemin' => array_map(fn (array $c) => ['x' => (int) $c['x'], 'y' => (int) $c['y']], $chemin),
            'cout' => $cout,
            'restant' => $restant,
            'restant_apres' => $trop ? $restant : max(0, $restant + $gain - $cout),
            'bonus_courant' => $gain,
            // SOL MEUBLE (lot H des restes, 2026-10-29) : CE pas t'enlise ici (dé impair, première case de sol meuble) — la
            // décision est prise par `FabriqueGrille`/`Grille`, pas recalculée par la manette.
            'enlise_sol' => ! $etat->enlise_sol && DeplacementHeros::solMeubleArrete($etat)
                && $grille->estArretSurImpair($x, $y),
            'pieges' => $this->deplacement->piegesConnusSur($quete, $chemin),
            // TRAVERSER LA PIERRE (décision de René, 2026-10-09) : le trajet
            // franchit-il de la ROCHE ? Décidé ici, sur la grille même que la
            // résolution — la manette prévient avant le second tap, elle ne le
            // devine pas. Sans intangible, aucune case de roche n'est sur le chemin.
            'traverse_roche' => collect($chemin)->contains(
                fn (array $c) => $grille->estRoche((int) $c['x'], (int) $c['y']),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDeplacement(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $x = $parametres['x'] ?? null;
        $y = $parametres['y'] ?? null;

        if (! is_numeric($x) || ! is_numeric($y)) {
            throw ValidationException::withMessages(['parametres' => 'Choisis d\'abord une case de destination.']);
        }

        $x = (int) $x;
        $y = (int) $y;

        $depart = ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];

        // Allonce du tour : le d6 a été lancé à la génération du menu et MÉMORISÉ
        // (le joueur l'a vu avant de choisir sa case). Repli : lancer si absent.
        // Raquettes de Vitesse : symétrique de `deDeplacementAnnule()`, même
        // point de passage que `MenuMoteur::deplacementDuTour()` — sous peine
        // que ce repli recalcule un total que le menu n'a pas annoncé.
        // LE SOCLE (Q1 du mode classique, 2026-11-17) : le même que le menu, `Groupe::socleDeDeplacement()`.
        $socle = $quete->groupe->socleDeDeplacement($personnage);
        $base = $socle['base'] + $this->equipement->bonusDeplacementActif($personnage, $quete);
        // UNTHREATENED MOVEMENT (FL-Q p. 7) : même prédicat que le menu
        // (`Quete::monstreActifRevele()`) — ce repli ne doit jamais annoncer
        // un total que `MenuMoteur::deplacementDuTour()` n'aurait pas donné.
        // ⚠ ÉTAT DE CHOC : la même UNION que `MenuMoteur::deplacementDuTour()`
        // (« can only roll one red movement die », AtOH p. 9) — sans elle, ce
        // repli rendait son d6 à un héros en choc dont le menu n'avait pas
        // mémorisé le jet.
        $totalTour = $etat->deplacement_tour ?? (new Deplacement($this->des))
            ->calculer($base, $this->equipement->deDeplacementAnnule($personnage) || $personnage->estEnChoc(), sansMenace: ! $quete->monstreActifRevele(), desDeBase: $socle['des'])
            ->total;
        // ⚠ Face RÉELLE d'abord (colonne persistée par le menu), jamais
        // reconstituée par soustraction — même défaut, même correctif que
        // l'option `se_deplacer` (contrat §« L'Armure de plates FAIT PERDRE
        // LE DÉ », 2026-09-24) : `totalTour > base ? totalTour - base : null`
        // rendait un dé annulé indiscernable d'un dé jamais lancé.
        $deDuTour = $etat->detail_deplacement_tour['des'][0]
            ?? ($totalTour > $base ? $totalTour - $base : null);

        // Déplacement FRACTIONNÉ (E1) : on dépense sur les points RESTANTS du tour.
        ['restant' => $restant, 'multiplicateur' => $multiplicateur] = $this->pointsDeplacement($personnage, $etat, $totalTour);

        if ($this->sorts->deplacementInterdit($personnage)) {
            throw ValidationException::withMessages([
                'parametres' => 'Impossible de bouger : tu es immobilisé.',
            ]);
        }

        // SOL MEUBLE (lot H des restes, 2026-10-29) : enlisé, et le dé du tour IMPAIR → il ne bouge pas. Le menu ne propose
        // déjà plus `se_deplacer` (`DeplacementHeros::destinations()` vide) : ce refus n'est que la garde du résolveur.
        if (DeplacementHeros::bloqueParSolMeuble($etat)) {
            throw ValidationException::withMessages([
                'parametres' => 'Enlisé dans le sol meuble : le dé de déplacement de ce tour est impair, tu ne bouges pas.',
            ]);
        }

        // Traverser la Pierre : tant que le buff tient (ce tour), la roche et
        // les portes closes ne barrent plus le chemin de CE héros — c'est
        // `DeplacementHeros::grille()` qui le sait.
        $grille = $this->grilleDeplacement($quete, $personnage);
        $chemin = $this->deplacement->chemin($quete, $personnage, $grille, (int) $etat->position_x, (int) $etat->position_y, $x, $y, $restant);

        if ($chemin === null || $chemin === []) {
            throw ValidationException::withMessages(['parametres' => 'Destination inaccessible (mur, case occupée ou sur place).']);
        }

        // ⚠ TRAVERSER N'EST PAS S'ARRÊTER : avec les figures effacées de la grille
        // (Rogue, Voile de Brume) ou un compagnon traversable (« on peut traverser
        // la case d'un autre héros, pas s'y arrêter » — LR p. 12, doc 16 §5), le
        // parcours accepterait volontiers une case occupée pour destination, et
        // deux figurines finiraient empilées. Idem le meuble franchi (Bracers,
        // Spiderstep), la mare, le brasier (Jungles of Delthrak p. 4) et le monstre
        // noyé dans la fumée (bombe fumigène). `DeplacementHeros::refusArret()` est
        // LE point de passage de ces quatre interdits — le même qui écarte la case
        // des `destinations` du menu : la grille RÉELLE sait encore ce qui est
        // occupé, pas celle du parcours.
        $reelle = $this->deplacement->grilleReelle($quete, $personnage);
        $refus = $this->deplacement->refusArret($quete, $reelle, $x, $y);

        if ($refus !== null) {
            throw ValidationException::withMessages(['parametres' => $refus]);
        }

        // ⚠ COÛT, pas nombre de cases (doc 18 §4, Rivière Gelée) : `chemin()`
        // rend déjà le trajet le MOINS CHER (Dijkstra), mais son NOMBRE de
        // cases n'est plus son coût dès qu'une case pondérée s'y trouve —
        // `coutChemin()` fait la somme réelle des points qu'il consommerait.
        $distance = $grille->coutChemin($chemin);
        // COURANT PORTEUR (lot H des restes, 2026-10-29) : un trajet qui traverse le courant porteur peut dépasser les points
        // restants de son gain — le même calcul que l'aperçu (`apercuDeplacement()`), jamais un second.
        $gainTrajet = $grille->gainDuTrajet((int) $etat->position_x, (int) $etat->position_y, $chemin);

        if ($distance > $restant + $gainTrajet) {
            throw ValidationException::withMessages([
                'parametres' => "Destination hors de portée : {$distance} points de déplacement pour {$restant} restants.",
            ]);
        }

        // LA LISTE BLANCHE (2026-10-10) : `se_deplacer.parametres.destinations` est
        // calculée par `DeplacementHeros::destinations()` — la même grille, le même
        // parcours, les mêmes refus d'arrêt que ce qui précède — et ce résolveur la
        // RELIT plutôt que de faire confiance à la case que le client lui renvoie.
        // Tout ce qu'elle ne publie pas est refusé : une case que la carte du
        // groupe ne montre pas (brouillard), en particulier, n'est jamais un but.
        if (! DeplacementHeros::figureParmi($this->deplacement->destinations($quete, $personnage, $etat, $restant), $x, $y)) {
            throw ValidationException::withMessages([
                'parametres' => 'Destination illégale : cette case ne figure pas parmi les cases proposées.',
            ]);
        }

        // LA PAUSE À LA RÉVÉLATION (lot E4, remarque 2, suite, 2026-12-03) : le premier pas qui fait voir une zone neuve — un couloir
        // (`couloirs_vus`), une salle que la vue atteint par une porte ouverte au départ — arrête la marche sur sa case. C'est une
        // troncature de plus du MÊME trajet, posée AVANT toutes les autres : un piège, un pont ou un chausse-trappe plus loin ne
        // partent pas, et aucun dé ne se lance pour une case que le héros n'atteindra pas. Décidée par `premierPasRevelant()`,
        // le calcul que la révélation écrit ensuite — jamais un second.
        $zoneNeuve = app(\App\Partie\Classique\CouloirsVus::class)->premierPasRevelant($quete, $chemin);

        if ($zoneNeuve !== null) {
            $chemin = array_slice($chemin, 0, $zoneNeuve['rang'] + 1);
            $x = $zoneNeuve['x'];
            $y = $zoneNeuve['y'];
        }

        // Contrôle du chemin (chemin BFS, arrivée incluse) :
        //  - piège caché TRAVERSÉ → déclenchement immédiat ; une fosse (ou un
        //    héros tombé) arrête DUREMENT le déplacement (doc 10 §5) ;
        //  - Œil du mineur : entrer sur une case rendant un piège caché adjacent
        //    le RÉVÈLE et interrompt la course sur cette case (arrêt SOUPLE : les
        //    points restants sont conservés, le héros peut réagir).
        // Racines entravantes (Jungles of Delthrak) : « un héros entrant dans une
        // case adjacente au monstre voit son mouvement stoppé net ». On tronque
        // AVANT le contrôle des pièges — les racines arrêtent la course, le
        // héros ne traverse donc pas les cases suivantes et ne peut pas y
        // déclencher de piège.
        //
        // ⚠ Il ne suffit PAS de raccourcir le chemin : plus bas, l'arrivée
        // retombe sur la destination DEMANDÉE quand aucun piège n'arrête le
        // héros. Sans réécrire $x/$y ici, le héros se téléportait à bon port en
        // ayant l'air d'avoir été stoppé.
        // Racines entravantes, puis chausse-trappes : deux raisons distinctes
        // d'écourter le même trajet, qui passent par le même recalage de $x/$y.
        //
        // `ignore_terrain_entravant` (Ronces complices, druide) : le porteur
        // traverse les deux sans ralentir. Le talent est passé aux DEUX
        // tronqueurs plutôt que testé ici : les monstres empruntent le même
        // code pour les chausse-trappes, et un `if` en amont aurait dispensé
        // les créatures aussi.
        //
        // GLACE GLISSANTE / GLISSIÈRE DE GLACE (doc 18 §4) : troisième raison
        // d'écourter le même trajet, glissée entre les deux précédentes —
        // `tronquerSurGlace()` remplit `$evenementGlace` (canal latéral, lu
        // plus bas ET après la résolution complète, dans `resoudre()`).
        $avantChausseTrappes = $this->tronquerSurGlace($quete, $this->tronquerSurRacines($quete, $chemin, $personnage), $personnage);
        $tronque = $this->tronquerSurChausseTrappes($quete, $avantChausseTrappes, $personnage, null, true);
        // « On any other roll result, their movement ends » (Chausse-trappes, *Rise of the Dread Moon* p. 2-3) : le MOUVEMENT
        // finit, pas seulement le pas — le reste des points est perdu (le tour, lui, continue : l'action reste). Partie d'essai du
        // lot E4 (classique), puis RPG et arène sur décision de René (2026-11-29) : c'est la même carte.
        $arretChausseTrappes = count($tronque) < count($avantChausseTrappes);

        // PONT DE CORDE (mode classique, lot E2 — F9907 q. 15 C) : la première case de pont du trajet lance le dé rouge, une
        // fois par tour ; 1-2, le héros s'y agrippe — le trajet s'arrête là. Rien n'est écrit avant le contrôle des pièges
        // (même statut que la glace ci-dessus) : le jet ne compte que si le héros ATTEINT la case de pont.
        $pont = app(\App\Partie\Classique\PontDeCorde::class)->jet($quete, $personnage, $etat, $tronque);
        if ($pont !== null && $pont['glisse']) {
            $tronque = array_slice($tronque, 0, $pont['index'] + 1);
        }

        // GLISSADE (mode classique, lot E2 — Crypte q. 10 A) : la case invisible arrête le trajet ; s'il l'atteint, il glisse
        // (plus bas, sur la case d'arrivée déjà déterminée, comme la glissière de glace).
        $rangGlissade = \App\Partie\Classique\Glissades::rangDansLeChemin($quete, $tronque);
        if ($rangGlissade !== null) {
            $tronque = array_slice($tronque, 0, $rangGlissade + 1);
        }
        // LABYRINTHE (mode classique, lot E2 — Morcar q. 7) : un tunnel arrête aussi le trajet ; on y lance les dés plus bas.
        $rangTunnel = \App\Partie\Classique\Labyrinthe::rangDansLeChemin($quete, $tronque);
        if ($rangTunnel !== null) {
            $tronque = array_slice($tronque, 0, $rangTunnel + 1);
        }

        if (count($tronque) < count($chemin)) {
            $chemin = $tronque;
            $derniere = end($chemin);
            $x = (int) $derniere['x'];
            $y = (int) $derniere['y'];
        }

        // TRAPPE DE TÉLÉPORTATION : une arrivée sur la jumelle ne se marche pas. La grille
        // (`Grille::parcoursPondere()`) fait s'achever le chemin sur la trappe franchie, et la
        // destination demandée est la jumelle : la trappe devient l'arrivée à résoudre, et
        // `teleporterSiTunnel()` pose le héros sur sa jumelle.
        if ($chemin !== [] && $grille->estPortail((int) end($chemin)['x'], (int) end($chemin)['y'])) {
            $x = (int) end($chemin)['x'];
            $y = (int) end($chemin)['y'];
        }

        $controle = $this->pieges->controlerChemin($groupe, $quete->carte, $personnage, $etat, $chemin, $depart);
        $interrompu = $controle['arret'] !== null;
        $arretDur = $controle['dur'] ?? false;
        $arrivee = $controle['arret'] ?? ['x' => $x, 'y' => $y];

        // « Their turn immediately ends » (livret p. 14) : un piège de sol
        // vient de se déclencher SUR LE CHEMIN. Chute de blocs SEULE diffère
        // ($attenteEcart posé) — le héros doit d'abord choisir où s'écarter,
        // et c'est CE choix qui fermera son tour (voir `$finTourPiegeSol`).
        $attenteEcart = $controle['attente_ecart'] ?? null;

        // Un héros MIS À TERRE par le bloc (`apres_chute`) ne choisit rien maintenant : son tour se ferme, le choix
        // l'attend à son prochain menu (`MenuMoteur`, option gratuite `creneauDeLOption()`).
        // Un piège dont la marche CONTINUE (`marche_continue` : Stalactite, Hache balancière — Frozen Horror p. 6) blesse sans
        // clore le tour : seuls les autres déclenchements le ferment.
        $declenchementsQuiArretent = array_filter($controle['declenchements'], fn (array $d) => empty($d['marche_continue']));
        if ($declenchementsQuiArretent !== [] && ($attenteEcart === null || ! empty($attenteEcart['apres_chute']))) {
            $this->finTourPiegeSol = true;
        }

        // ⚠ Un piège peut avoir arrêté le héros AVANT la case de glace que
        // `tronquerSurGlace()` visait (elle n'est qu'une borne SUPÉRIEURE du
        // trajet, posée avant le contrôle des pièges — même statut que la
        // chausse-trappe juste au-dessus). Le héros qui n'atteint jamais la
        // case ne doit ni saigner, ni voir son tour forcé.
        if ($this->evenementGlace !== null
            && ((int) $arrivee['x'] !== $this->evenementGlace['x'] || (int) $arrivee['y'] !== $this->evenementGlace['y'])) {
            $this->evenementGlace = null;
        }

        // PONT DE CORDE : le jet ne compte que si le héros a atteint sa case — elle est sur le trajet, au plus loin à l'arrivée.
        if ($pont !== null) {
            $rangArrivee = collect($chemin)->search(fn ($c) => (int) $c['x'] === (int) $arrivee['x'] && (int) $c['y'] === (int) $arrivee['y']);
            if ($rangArrivee !== false && $pont['index'] <= $rangArrivee) {
                app(\App\Partie\Classique\PontDeCorde::class)->appliquer($groupe, $personnage, $etat, $pont);
            }
        }

        // TUNNEL DE GLACE (doc 18 §4) : résolu sur la case d'ARRIVÉE déjà
        // déterminée (piège/racines/glace pris en compte) — jamais avant, sinon
        // un héros stoppé net par un piège avant l'entrée « traverserait » quand
        // même. `teleporterSiTunnel()` refuse elle-même une sortie occupée ou
        // une salle non découverte : `null` veut dire « rien ne bouge ».
        $entreeTunnel = $arrivee;
        $teleportation = $this->teleporterSiTunnel($quete, $personnage, (int) $arrivee['x'], (int) $arrivee['y']);

        if ($teleportation !== null) {
            $arrivee = $teleportation;
        }

        // TUNNEL DE GLACE, MODE CLASSIQUE (lot E2 — F5815 p. 3 : « After moving from one tunnel entrance to the other, the
        // hero's or monster's turn is over ») : le tour s'arrête ; la salle d'arrivée se révèle (le tunnel ne demande pas
        // qu'elle soit découverte : `teleporterSiTunnel()`).
        if ($teleportation !== null && $quete->estConstruite()
            && ($this->terrainSur($quete, (int) $entreeTunnel['x'], (int) $entreeTunnel['y'])['effet']['teleportation'] ?? null) === true) {
            $this->finTourPiegeSol = true;
            $this->revelerSalleEn($quete, (int) $arrivee['x'], (int) $arrivee['y'], $personnage);
        }

        // GLISSIÈRE DE GLACE, MODE CLASSIQUE (lot E2 — F5815 p. 3 : « Any hero who does step onto this slippery chute of ice is
        // whisked away in the direction indicated by the arrow. The hero immediately moves to the last square of the slide.
        // (More than one hero may occupy the exit square.) ») : la case de sortie est celle de l'auteur (`terrain[].sortie`) ;
        // le dé et la fin du tour restent ceux de la tuile (`tronquerSurGlace()`).
        $glissiere = $teleportation === null && $quete->estConstruite()
            ? ($this->terrainSur($quete, (int) $arrivee['x'], (int) $arrivee['y'])['sortie'] ?? null) : null;
        if ($glissiere !== null) {
            $arrivee = $glissiere;
            $this->finTourPiegeSol = true;
            $this->revelerSalleEn($quete, (int) $arrivee['x'], (int) $arrivee['y'], $personnage);
        }

        // GLISSADE (mode classique, lot E2 — Crypte q. 10 A) : « slides all the way down onto the space marked "X" and their
        // movement is done (but they may still take an action) » — l'arrivée devient la case X (ou la plus proche, libre) ;
        // le déplacement est fini (plus bas), le tour ne l'est pas.
        $glissade = $teleportation === null && $glissiere === null
            ? app(\App\Partie\Classique\Glissades::class)->glisser($groupe, $quete, $personnage, $arrivee) : null;
        if ($glissade !== null) {
            $arrivee = $glissade['arrivee'];
            $this->revelerSalleEn($quete, (int) $arrivee['x'], (int) $arrivee['y'], $personnage);
        }

        // LABYRINTHE (mode classique, lot E2 — Morcar q. 7) : arrivé sur un tunnel, deux dés rouges ; il choisira où ressortir
        // (menu `sortir_labyrinthe_{de}`). Son déplacement est fini.
        $labyrinthe = $teleportation === null && $glissiere === null && $glissade === null
            ? app(\App\Partie\Classique\Labyrinthe::class)->entrer($groupe, $quete, $personnage, $arrivee) : null;

        // TRAPPE DE TÉLÉPORTATION : le passage jette son dé (`passageDeTrappe()`, null pour un
        // tunnel de glace), et la marche s'achève là — « the hero's turn is over » (F7539 p. 15).
        $passage = $teleportation !== null ? $this->passageDeTrappe($quete, $entreeTunnel) : null;

        if ($passage !== null) {
            $this->finTourPiegeSol = true;
        }

        // Chemin RÉELLEMENT parcouru (jusqu'à l'arrêt éventuel) → pour l'animation
        // case-par-case côté table (E4) et le décompte des points dépensés.
        // ⚠ Calculé sur `$entreeTunnel`, PAS sur `$arrivee` : la téléportation
        // n'est pas un pas de plus, le héros ne « marche » pas jusqu'à l'autre
        // extrémité — `cheminJusqua()` chercherait une case qui n'est pas sur
        // le chemin BFS et rendrait le trajet ENTIER, gonflant le décompte de
        // points dépensés.
        $cheminParcouru = $this->cheminJusqua($chemin, $entreeTunnel);
        $parcourue = count($cheminParcouru); // nombre de CASES — animation et champ `distance` du payload
        // ROCHER ROULANT (2026-10-23) : le passage de sa case déclencheur se compte sur le trajet RÉELLEMENT parcouru, ici.
        // Le dernier héros debout à la franchir fait tomber le rocher (`MoteurDanger::franchissementDuHeros()`).
        app(MoteurDanger::class)->franchissementDuHeros($groupe, $quete, $personnage, $cheminParcouru);

        // TERRAIN GÊNANT ignoré (talent `ignore_terrain_entravant`) : un effet
        // automatique que rien n'annonce est injouable — le popup du talent dit
        // POURQUOI ce trajet n'a pas coûté double, mais seulement quand il a
        // vraiment traversé du sable, de la toile ou de la jungle.
        if ($this->sorts->terrainEntravantIgnore($personnage) && $this->traverseTerrainEntravant($quete, $cheminParcouru)) {
            $noeudTerrain = $this->talents->noeud($personnage, 'ignore_terrain_entravant');

            if ($noeudTerrain !== null) {
                $this->annonces->annoncer($personnage, $noeudTerrain, 'franchit le terrain gênant sans ralentir');
            }
        }

        // Animation case-par-case (table) : le trajet réel du héros (type
        // « heros » pour coller aux figurines EtatGroupe — l'acteur, lui, est
        // « personnage »).
        if ($cheminParcouru !== []) {
            $this->mouvementsAnime[] = [
                'type' => 'heros',
                'id' => (int) $personnage->id,
                'depart' => $depart,
                'chemin' => $cheminParcouru,
            ];
        }

        // ⚠ POINTS dépensés, pas cases traversées (doc 18 §4, Rivière Gelée :
        // 3 cases de rivière coûtent 6, pas 3) — distinct de `$parcourue`
        // ci-dessus, qui reste le compte de cases pour l'animation et le champ
        // `distance` du payload. Un arrêt DUR (piège immobilisant / chute)
        // TERMINE le mouvement ; un arrêt SOUPLE (détection) ou une arrivée
        // normale conservent les points restants (on pourra se redéplacer /
        // désamorcer puis continuer). Le mouvement restant sera FORFAIT à la
        // première action hors mouvement.
        // SOL MEUBLE (`arret_sur_impair`, Spirit Queen q. 10 note B, lot H des restes, 2026-10-29) : un dé de déplacement IMPAIR
        // arrête le héros sur la première case de sol meuble qu'il entre — `FabriqueGrille::pour()` n'a laissé aucune autre case
        // de la salle à atteindre. L'arrivée RÉELLE décide (un piège ou une racine qui arrête avant la case n'enlise pas). Un dé
        // PAIR libère un héros enlisé, qui marche ce tour de base + d6. `$enlisementSol` est publié, puis annoncé (`JournalCombat`).
        $enliseSol = (bool) $etat->enlise_sol;
        $enlisementSol = null;
        $arretSol = ! $etat->enlise_sol
            && DeplacementHeros::solMeubleArrete($etat)
            && ((int) $arrivee['x'] !== $depart['x'] || (int) $arrivee['y'] !== $depart['y'])
            && $grille->estArretSurImpair((int) $arrivee['x'], (int) $arrivee['y']);

        if ($arretSol) {
            $entreeSol = $this->terrainSur($quete, (int) $arrivee['x'], (int) $arrivee['y']) ?? [];
            $perteSol = (int) (($entreeSol['effet']['arret_sur_impair'] ?? 1));
            $nomSol = (string) ($entreeSol['nom'] ?? 'Sol meuble');

            $retenusSol = $this->degats->infligerAHeros($personnage, $perteSol, self::SOURCE_DEGATS_TERRAIN, ['terrain' => $nomSol]);
            $enliseSol = true;
            $enlisementSol = ['etat' => 'enlise', 'terrain' => $nomSol, 'degats' => $retenusSol];

            if ($retenusSol > 0 && (int) $personnage->fresh()->pv_body === 0) {
                $etat->update(['tombe' => true]);
            }
        } elseif ($etat->enlise_sol && ! DeplacementHeros::solMeubleArrete($etat)) {
            $enliseSol = false;
            $enlisementSol = ['etat' => 'degage', 'terrain' => 'Sol meuble', 'degats' => 0];
        }

        $couteParcouru = $grille->coutChemin($cheminParcouru);
        // Le courant porteur NE SE PREND QUE sur le trajet réellement parcouru : un piège qui arrête avant la case ne donne rien.
        $gainParcouru = $grille->gainDuTrajet($depart['x'], $depart['y'], $cheminParcouru);
        // L'enlisement arrête la marche sur la case : la salle n'a rien de plus à offrir ce tour.
        $restantApres = ($arretDur || $passage !== null || $arretSol || $glissade !== null || $labyrinthe !== null || $arretChausseTrappes) ? 0 : max(0, $restant + $gainParcouru - $couteParcouru);
        $mouvementFini = $arretDur || $restantApres <= 0 || $arretSol;

        // LA PAUSE, publiée comme une décision (remarque 2, suite) : le héros s'arrête SUR la case qui découvre, et sa marche reste
        // ouverte — points gardés, le tour aussi. Une autre raison d'arrêt à la même case (piège dur, sol meuble…) la clôt : alors
        // le fil dit cette raison, et la révélation se lit sur la carte.
        $pause = $zoneNeuve !== null && (int) $arrivee['x'] === $zoneNeuve['x'] && (int) $arrivee['y'] === $zoneNeuve['y']
            && ! $mouvementFini && $restantApres > 0;

        $etat->update([
            'position_x' => $arrivee['x'],
            'position_y' => $arrivee['y'],
            'deplacement_restant' => $restantApres,
            'a_deplace' => $mouvementFini,
            // SOL MEUBLE (lot H des restes, 2026-10-29) : enlisé par ce pas, dégagé par un dé pair, ou inchangé.
            'enlise_sol' => $enliseSol,
            // Chute de blocs : posé si le héros doit s'écarter (colonne, pas
            // cache — voir la migration `piege_a_ecarter`) ; sinon explicitement
            // effacé, un menu régénéré après tunnel/téléportation ne doit pas
            // hériter d'un choix qui ne le concerne plus.
            'piege_a_ecarter' => $attenteEcart,
        ]);

        // SALLE DANGEREUSE, moment « fin de déplacement » (la forge des nains, Kellar's Keep q. 4 note D) : « any hero who
        // ends their move in his room must immediately roll 1 combat die ». Le déplacement finit sur `$arrivee`, téléportation
        // comprise : c'est là, et seulement là, que la forge frappe. Un héros qui ne fait que traverser la salle ne roule pas.
        $this->salleDangereuseFrappe($groupe, $quete, $personnage, $etat->fresh(), MotsClesMobilier::MOMENT_FIN_DEPLACEMENT);

        $payload = [
            'type' => 'deplacement',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'de' => $deDuTour,
            'deplacement_total' => $totalTour * ($multiplicateur > 1 ? $multiplicateur : 1),
            'multiplicateur_sort' => $multiplicateur,
            'distance' => $parcourue,
            'depart' => $depart,
            'chemin' => $cheminParcouru, // animation case-par-case (table, E4)
            'vers' => $arrivee,
            'deplacement_restant' => $restantApres,
            'interrompu' => $interrompu,
            'arret_detection' => $interrompu && ! $arretDur, // stoppé par un talent de détection (Œil du mineur)
            'pieges_declenches' => $controle['declenchements'],
            // LIANES esquivées en chemin (p. 4 : « they successfully dodge the
            // vines and may continue ») : le jet a eu lieu, il se VOIT.
            'pieges_esquives' => $controle['esquives'] ?? [],
            'pieges_reveles' => $controle['detections'], // révélés en chemin par la détection adjacente
            // *Sens du piège* (Explorateur) : AVERTIS mais toujours cachés — ils
            // ne sont pas posés sur le plateau, seul l'Explorateur les sait là.
            'pieges_pressentis' => $controle['alertes'] ?? [],
        ];

        // MOBILIER / TERRAIN GÊNANT franchis par une PIÈCE ou un BUFF (Bracers of
        // the Wild, Spiderstep Elixir) : le talent a son popup, eux n'ont aucun
        // nœud à annoncer — le payload le dit, et le fil le lit
        // (`JournalCombat::jetsDeTerrain()`). Seulement quand le trajet a
        // RÉELLEMENT croisé un meuble ou du terrain gênant.
        $franchi = [];

        if ($this->sorts->mobilierFranchi($personnage)
            && collect($cheminParcouru)->contains(fn (array $c) => $reelle->estMobilier((int) $c['x'], (int) $c['y']))) {
            $franchi[] = 'mobilier';
        }

        if ($this->sorts->terrainEntravantIgnore($personnage)
            && $this->talents->noeud($personnage, 'ignore_terrain_entravant') === null
            && $this->traverseTerrainEntravant($quete, $cheminParcouru)) {
            $franchi[] = 'terrain gênant';
        }

        if ($franchi !== []) {
            $payload['franchit'] = $franchi;
        }

        // LA PAUSE À LA RÉVÉLATION (lot E4, remarque 2, suite) : publiée, pour que le fil dise POURQUOI le héros s'arrête — et que
        // l'arrêt ne paraisse pas un bug. La marche reste ouverte : `deplacement_restant` la dit déjà.
        if ($pause) {
            $payload['pause_revelation'] = [
                'x' => $zoneNeuve['x'],
                'y' => $zoneNeuve['y'],
                'salles' => $zoneNeuve['salles'],
                'cases_couloir' => $zoneNeuve['cases_couloir'],
            ];
        }

        // GLACE GLISSANTE / GLISSIÈRE DE GLACE — annonce ET dégâts. Un effet
        // automatique que rien n'annonce est injouable : la « chute » narrative
        // et la fin de tour forcée (appliquée par `resoudre()`, qui lit ce même
        // `$evenementGlace` APRÈS ce retour) doivent apparaître dans le payload
        // que la manette reçoit, pas seulement dans son EFFET.
        if ($this->evenementGlace !== null) {
            $payload['terrain'] = [
                'nom' => $this->evenementGlace['terrain'],
                'chute' => $this->evenementGlace['chute'],
                'fin_tour' => $this->evenementGlace['fin_tour'],
            ];

            if ($this->evenementGlace['degats_pv_body'] > 0) {
                $retenus = $this->degats->infligerAHeros(
                    $personnage, $this->evenementGlace['degats_pv_body'], self::SOURCE_DEGATS_TERRAIN,
                    ['terrain' => $this->evenementGlace['terrain']],
                );
                $payload['terrain']['degats'] = $retenus;

                // C4, comme tout dégât qui vide la jauge : un héros à 0 PV de
                // Body tombe, relevable — même geste que `saignerParConditions()`
                // et `rongerParRejetons()` juste à côté.
                if ($retenus > 0 && (int) $personnage->fresh()->pv_body === 0) {
                    $etat->update(['tombe' => true]);
                }
            }
        }

        // RIVIÈRE GELÉE (doc 18 §4) — troisième famille de dégâts de terrain,
        // à côté de `tronquerSurGlace()` (dégâts qui ARRÊTENT le tour) et
        // `saignerParTerrain()` (dégâts RÉCURRENTS, par tour) : ici, des
        // dégâts SANS arrêt — chaque case de rivière ENTRÉE inflige son
        // propre jet, mais aucune ne coupe le mouvement (à la différence de
        // Glace glissante / Glissière). Balayée sur `$cheminParcouru`, le
        // chemin RÉELLEMENT foulé (pièges/racines/tunnel déjà résolus) —
        // jamais sur `$chemin` brut, pour ne jamais faire saigner une case
        // que le héros n'a en fait pas atteinte.
        ['degats' => $degatsRiviere, 'jets' => $jetsTerrain] = $this->saignerSurRiviere($quete, $cheminParcouru, $personnage);

        // CHAQUE jet de terrain est publié (Brasier : « roll 1 combat die », un
        // crâne fait mal, une autre face ne fait rien — les deux se VOIENT).
        if ($jetsTerrain !== []) {
            $payload['terrain_jets'] = $jetsTerrain;
        }

        if ($degatsRiviere > 0) {
            // Le NOM du terrain qui a blessé, jamais un nom en dur : la rivière
            // gelée et le brasier passent ici tous les deux.
            $nomTerrain = (string) ($jetsTerrain[array_key_first(array_filter($jetsTerrain, fn (array $j) => $j['degats'] > 0))]['terrain'] ?? 'Terrain');

            $retenus = $this->degats->infligerAHeros(
                $personnage, $degatsRiviere, self::SOURCE_DEGATS_TERRAIN, ['terrain' => $nomTerrain],
            );
            // Additif plutôt qu'écrasant : la Glace glissante/Glissière ci-dessus
            // a pu poser son propre `payload['terrain']` sur une autre case du
            // même trajet (rare, mais possible) — on cumule les dégâts plutôt que
            // de perdre l'un des deux évènements.
            $payload['terrain'] ??= ['nom' => $nomTerrain, 'chute' => false, 'fin_tour' => false];
            $payload['terrain']['degats'] = ($payload['terrain']['degats'] ?? 0) + $retenus;

            if ($retenus > 0 && (int) $personnage->fresh()->pv_body === 0) {
                $etat->update(['tombe' => true]);
            }
        }

        // TUNNEL DE GLACE — même raison : la case d'arrivée réelle n'est plus
        // celle demandée, la manette doit le voir pour ne pas croire à un bug
        // d'affichage.
        if ($teleportation !== null) {
            $payload['teleportation'] = ['de' => $entreeTunnel, 'vers' => $teleportation];
        }

        // TRAPPE : le passage est publié tel qu'il s'est joué (le dé, la face, la perte), et la
        // perte est imputée comme celle du terrain — une source de terrain, jamais une réaction.
        if ($passage !== null) {
            $payload['teleportation']['passage'] = $passage + ['retenus' => 0];

            if ($passage['degats'] > 0) {
                $retenus = $this->degats->infligerAHeros(
                    $personnage, $passage['degats'], self::SOURCE_DEGATS_TERRAIN, ['terrain' => $passage['nom']],
                );
                $payload['teleportation']['passage']['retenus'] = $retenus;

                if ($retenus > 0 && (int) $personnage->fresh()->pv_body === 0) {
                    $etat->update(['tombe' => true]);
                }
            }
        }

        // SOL MEUBLE : publié tel qu'il s'est joué (enlisé et ses PV, ou dégagé), pour que le fil le dise.
        if ($enlisementSol !== null) {
            $payload['enlisement_sol'] = $enlisementSol;
        }

        // COURANT PORTEUR : le gain pris sur le trajet réel, publié pour que le fil dise « +N cases » (un gain qui ne se dirait pas
        // ferait croire à un déplacement plus long que la carte).
        if ($gainParcouru > 0) {
            $payload['bonus_courant'] = $gainParcouru;
        }

        // VENTS DE COULOIR (*The Tower of Air*, q. 12, lot H des restes, 2026-10-29) : un dé de combat à la FIN du mouvement sur un
        // couloir venté. Bouclier : un choix EN ATTENTE (`vent_choix`, menu forcé). Crâne : Zargon pousse, la position publiée est
        // alors celle de la poussée, et ses pièges et jets de terrain rejoignent ceux du mouvement.
        $vent = $this->ventDeFinDeMouvement($groupe, $quete, $personnage, $etat, $arrivee, $depart);

        if ($vent !== null) {
            $payload['vent'] = $vent;

            if (($vent['etat'] ?? null) === 'zargon') {
                $payload['vers'] = $vent['vers'];
            }

            if (($vent['pieges'] ?? []) !== []) {
                $payload['pieges_declenches'] = array_values([...(array) ($payload['pieges_declenches'] ?? []), ...$vent['pieges']]);
            }

            if (($vent['terrain_jets'] ?? []) !== []) {
                $payload['terrain_jets'] = array_values([...(array) ($payload['terrain_jets'] ?? []), ...$vent['terrain_jets']]);
            }
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        // EMBUSCADE (Dreadshifter) : « the first time a hero moves into the 8
        // squares surrounding this object, replace it with the monster — it may
        // move and attack immediately ». Après le mouvement et son journal : le
        // groupe lit d'abord le pas, puis ce qui en surgit.
        foreach (app(MoteurEmbuscade::class)->declenchees($quete, $cheminParcouru) as $embusque) {
            $payload['embuscades'][] = $this->declencherEmbuscade($groupe, $quete, $embusque, $personnage);
        }

        // DREAD SKULL : « as soon as a hero SEES a Dread Skull » — pendant la marche, donc depuis
        // CHAQUE case du chemin, la case de départ comprise (René : il tire dès qu'il est vu, aussi
        // en plein déplacement). Une seule fois : la figure révélée n'est plus cachée.
        $casesVues = array_map(
            fn (array $c) => ['x' => (int) $c['x'], 'y' => (int) $c['y'], 'personnage_id' => (int) $personnage->id],
            [$depart, ...$cheminParcouru],
        );

        foreach (app(MoteurTourelle::class)->apparitionsEnVue($quete, $casesVues) as $vue) {
            $payload['apparitions'][] = $this->declencherApparition($groupe, $quete, $vue['instance'], $personnage);
        }

        return $payload;
    }

    /**
     * Tronque le chemin BFS à la case d'arrivée EFFECTIVE (incluse) : le trajet
     * réellement parcouru quand un piège interrompt la course avant la
     * destination. Sans interruption, rend le chemin complet.
     *
     * @param  list<array{x: int, y: int}>  $chemin
     * @param  array{x: int, y: int}  $arrivee
     * @return list<array{x: int, y: int}>
     */
    /**
     * Points de déplacement RESTANTS du tour (E1). Au PREMIER usage du tour
     * (restant null), le pool est initialisé au total du tour × Vent Véloce — le
     * buff est appliqué ET consommé à ce moment, une seule fois ; ensuite on lit
     * simplement le restant mémorisé. Partagé par le déplacement et le saut
     * au-dessus d'une fosse (le saut fait partie du mouvement, E3).
     *
     * @return array{restant: int, multiplicateur: int}
     */
    private function pointsDeplacement(
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        int $totalTour,
        bool $consommer = true,
    ): array {
        if ($etat->deplacement_restant !== null) {
            return ['restant' => (int) $etat->deplacement_restant, 'multiplicateur' => 1];
        }

        $multiplicateur = $this->sorts->multiplicateurDeplacement($personnage);

        // ⚠ `$consommer` existe pour l'APERÇU de trajet, et pour lui seul :
        // regarder où l'on irait ne doit RIEN dépenser. Sans ce garde-fou, le
        // premier tap sur la mini-carte brûlait le buff de Vent Véloce, et la
        // portée réelle du héros retombait à sa valeur normale au moment de
        // valider — un calcul de portée dupliqué côté aperçu aurait, lui,
        // dérivé au premier changement de règle (la faute maison).
        //
        // ⚠ Le buff tombe par sa DURÉE (`prochain_deplacement`, errata 2021
        // B4), et non plus par sa clé : c'est ici, à l'ouverture de la réserve
        // de cases, que le porteur « se déplace » pour la première fois du
        // tour. `consommerBuffs('deplacement_multiplie')` faisait la même chose
        // pour le seul Vent Véloce — mais tant que le buff portait `ce_tour`,
        // un tour fini sans bouger l'effaçait quand même.
        if ($consommer) {
            $this->sorts->expirerBuffs($personnage, DureeEffet::PROCHAIN_DEPLACEMENT);
        }

        // Potion de dextérité : « adds 5 movement squares to your next dice
        // roll ». Des cases EN PLUS, donc ajoutées après le multiplicateur —
        // une potion de vitesse ne double pas le bonus de l'autre potion.
        // ⚠ `MenuMoteur` doit annoncer le même total, sans quoi le menu offre
        // une portée que le résolveur refusera.
        $bonus = $this->sorts->bonusDes($personnage, 'bonus_deplacement');

        return [
            'restant' => $totalTour * $multiplicateur + $bonus,
            'multiplicateur' => $multiplicateur,
        ];
    }

    private function cheminJusqua(array $chemin, array $arrivee): array
    {
        $parcouru = [];

        foreach ($chemin as $case) {
            $parcouru[] = $case;

            if ((int) $case['x'] === (int) $arrivee['x'] && (int) $case['y'] === (int) $arrivee['y']) {
                break;
            }
        }

        return $parcouru;
    }

    /**
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreAttaque(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        Personnage $personnage,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $cibleId = (int) ($parametres['cible_id'] ?? 0);
        $lancer = (bool) ($option['lancer'] ?? false);
        // ARÈNE, lot T5 : la manœuvre du combattant seul — une frappe à 2 dés, au contact seulement.
        $manoeuvre = ($option['type'] ?? null) === \App\Partie\Arene\ManoeuvreSolo::TYPE_ATTAQUE;

        if ($manoeuvre) {
            $lancer = false;
        }

        // Depuis 2026-09-18 (sous-choix), l'option `attaquer` / `lancer` ne
        // porte plus UNE arme : elle porte `parametres.armes[]`, une entrée
        // par arme en main. `entreeChoisie()` revalide `parametres.cle` contre
        // CETTE liste — le même garde-fou que pour un sort ou un objet, sinon
        // un client choisirait son arme courte à la portée de la longue.
        //
        // ⚠ Furie, Force de la Montagne… n'ont PAS de liste d'armes (elles
        // frappent toujours de la main droite, ou à mains nues) : leur
        // `parametres.cibles`/`parametres.arme` restent au niveau de
        // l'OPTION, comme avant cette conversion — ce n'est pas un repli
        // défensif, ce sont deux formes d'options distinctes qui partagent le
        // même type `attaque`.
        $armes = (array) data_get($option, 'parametres.armes', []);

        if ($armes !== []) {
            $entree = $this->entreeChoisie($option, $parametres, 'armes');
            $slotArme = (string) ($entree['slot'] ?? 'arme_principale');
            $legales = $entree['cibles'] ?? null;
        } else {
            $slotArme = (string) ($option['parametres']['arme'] ?? 'arme_principale');
            $legales = $option['parametres']['cibles'] ?? null;
        }

        // Ciblage en deux temps : l'option (ou l'entrée choisie ci-dessus) ne
        // vaut plus pour UNE cible, elle joint la liste des cibles légales.
        // C'est donc cette liste qui porte la légalité — et non plus
        // l'identifiant d'option que le contrôleur validait contre le menu.
        // Sans cette vérification, un client pourrait viser n'importe quel
        // monstre de la quête, hors portée et hors ligne de vue : la garde
        // n'est pas défensive, elle REMPLACE celle que le repli des options
        // vient de retirer.
        if (is_array($legales)) {
            $ids = array_map(
                static fn ($c) => (int) (is_array($c) ? ($c['id'] ?? 0) : $c),
                $legales,
            );

            if (! in_array($cibleId, $ids, true)) {
                throw ValidationException::withMessages([
                    'parametres' => 'Cible invalide : ce monstre ne fait pas partie des cibles proposées (hors portée, hors ligne de vue ou déjà hors jeu).',
                ]);
            }
        }

        $instance = $quete->instancesMonstres()
            ->whereKey($cibleId)
            ->where('etat', 'actif')
            ->where('revele', true)
            ->with('monstre')
            ->first();

        if ($instance === null) {
            throw ValidationException::withMessages(['option_id' => 'Cible invalide : ce monstre n\'est pas une cible active et visible dans la quête.']);
        }

        // DUAL-WIELDING : `$slotArme` (calculé plus haut, depuis l'entrée
        // choisie ou depuis l'option) dit AVEC QUELLE MAIN on frappe — le
        // résolveur relit le slot plutôt que de supposer la main droite.
        if (! in_array($slotArme, ['arme_principale', 'arme_secondaire'], true)) {
            throw ValidationException::withMessages(['option_id' => 'Main inconnue pour cette attaque.']);
        }

        $ligneArme = $personnage->inventaire()->where('emplacement', $slotArme)->with('objet')->first();
        $armePrincipale = $ligneArme?->objet;

        // Un bouclier n'attaque pas : si la main gauche n'en tient pas d'autre,
        // l'option est périmée (le joueur a rangé son arme entre-temps).
        if ($armePrincipale !== null && ! empty($armePrincipale->effet['incompatible_deux_mains'])) {
            throw ValidationException::withMessages([
                'option_id' => "« {$armePrincipale->nom} » ne frappe pas : c'est un bouclier.",
            ]);
        }

        // Arme à distance équipée (Arbalète, ObjetSeeder `portee: distance`) :
        // permet d'attaquer un monstre non adjacent en ligne de vue dégagée
        // (Tir précis, nœud elfe) ; `inutilisable_adjacent` l'interdit au contact.
        $armeADistance = ($armePrincipale?->effet['portee'] ?? null) === 'distance';

        // Arme longue (Bâton, Épée longue) : le contact inclut les diagonales.
        $adjacentes = $this->heroAuContact(
            $instance,
            (int) $etat->position_x,
            (int) $etat->position_y,
            (bool) ($armePrincipale?->effet['attaque_diagonale'] ?? false),
        );

        // Une arme JETÉE porte à distance le temps de son vol : la hache à main
        // n'est pas une arme de tir, mais on peut la lancer.
        if ($lancer) {
            if (! (bool) ($armePrincipale?->effet['jetable'] ?? false)) {
                throw ValidationException::withMessages(['option_id' => 'Cette arme ne se lance pas.']);
            }
            $armeADistance = true;
        }

        if (! $adjacentes && $manoeuvre) {
            throw ValidationException::withMessages(['option_id' => 'La manœuvre ne frappe qu\'une créature au contact.']);
        }

        if (! $adjacentes) {
            if (! $armeADistance) {
                throw ValidationException::withMessages(['option_id' => 'Cible hors de portée : l\'attaque exige une case adjacente.']);
            }

            // Une arme JETABLE visée hors contact PART : seule l'option `lancer`
            // la supprime (`consommerArmeLancee()`). Le menu ne l'offre plus sous
            // `attaquer` ; ce garde-fou refuse un menu périmé ou un choix forgé —
            // sinon la Dague de jet magique (`portee: distance` ET `jetable`)
            // tirerait sans fin sans jamais quitter la main.
            if (! $lancer && (bool) ($armePrincipale?->effet['jetable'] ?? false)) {
                throw ValidationException::withMessages([
                    'option_id' => "« {$armePrincipale->nom} » se lance à distance (elle est alors perdue) : choisissez « Lancer ».",
                ]);
            }

            $grille = $this->grille($quete, exceptPersonnageId: $personnage->id);
            // FAVEUR « Deadeye » (Hopekins Rest) : revalidée ici comme au menu.
            // Une figure se vise par UNE de ses cases (`ligneDeVueEmprise()`) — la même règle que le menu.
            if (! $grille->ligneDeVueEmprise(
                (int) $etat->position_x, (int) $etat->position_y,
                (int) $instance->position_x, (int) $instance->position_y,
                $instance->monstre->emprise()['l'], $instance->monstre->emprise()['h'],
                figuresBloquent: $this->faveurs->figuresBloquentPour($personnage),
            )) {
                throw ValidationException::withMessages(['option_id' => 'Cible hors de vue : aucune ligne de tir dégagée.']);
            }
        } elseif ($lancer && ($armePrincipale?->interditAuContact(true) ?? false)) {
            // Seul le LANCER au contact reste refusé (« cannot be used on an adjacent target »).
            // Un `attaquer` au contact d'une arme qui refuse le contact n'est plus une erreur :
            // le héros frappe À MAINS NUES (René, 2026-10-15), décidé dans `frapper()`.
            throw ValidationException::withMessages([
                'option_id' => "« {$armePrincipale->nom} » ne peut pas être utilisée au corps-à-corps.",
            ]);
        }

        $tirADistance = ! $adjacentes;

        // FURIE (Berserker) — « As an action, you may lose up to 2 Body Points
        // to immediately make an attack. Add additional Attack dice equal to
        // the number of Body Points you lose. » Le sang se verse AVANT le jet :
        // ce sont les PV perdus qui donnent les dés. Le montant vient du MENU
        // (`parametres.furie`, une option par valeur), donc du serveur — jamais
        // du client, qui n'envoie que sa cible.
        $furie = $this->payerLaFurie($personnage, $etat, $option);

        // FORCE DE LA MONTAGNE (Moine) — « Roll 2 additional Attack dice on an
        // UNARMED attack ». Même forme que la Furie : le menu nomme la
        // technique dans `parametres.style`, le résolveur la paie et rend les
        // dés. Elle épuise le Style de la Terre, pas un compteur de quête.
        $poing = $this->activerPoingDeMontagne($personnage, $etat, $option);

        $payload = $this->frapper(
            $groupe, $quete, $etat, $personnage, $instance,
            tirADistance: $tirADistance,
            lancer: $lancer,
            desBonus: $furie + $poing,
            ligneArme: $ligneArme,
            meta: [
                'option_id' => $option['id'],
                'libelle' => $option['libelle'] ?? null,
                ...($furie > 0 ? ['furie' => $furie] : []),
                ...($poing > 0 ? ['style_mains_nues' => $poing] : []),
                ...($manoeuvre ? ['manoeuvre' => true] : []),
            ],
            acteur: $acteur,
            desImposes: $manoeuvre ? \App\Partie\Arene\ManoeuvreSolo::DES_ATTAQUE : null,
        );

        if (! $manoeuvre && $this->ambidextrie($personnage, $etat, $armePrincipale)) {
            $payload['attaque_supplementaire'] = true;
            $payload['ambidextrie'] = true;
        }

        return $payload;
    }

    /**
     * AMBIDEXTRIE (Rogue) — « Once per turn, when you attack with a shortsword
     * or dagger you may make one additional attack with a dagger. »
     *
     * Rendue par le même canal que la Potion d'héroïsme (`attaque_supplementaire`)
     * : une frappe de plus au-delà du créneau d'action, que le menu propose au
     * tour suivant l'attaque. Branchée sur le chemin du MENU seulement — une
     * riposte hors tour n'ouvre pas de seconde attaque, il n'y aurait pas de tour
     * pour la jouer.
     *
     * La seconde frappe se fait avec l'arme ÉQUIPÉE, pas avec une dague de main
     * gauche — et ce n'est PAS une divergence : Avalon Hill a tranché que la
     * capacité s'utilise avec une seule arme, sans Bandoulière ni seconde
     * dague, « les deux attaques étant faites avec la même arme (comme le
     * Fléau des Orques) » (compilation d'errata Ye Olde Inn, errata 2021 B3,
     * 2026-10-01). On l'avait écrit comme un écart de 1 dé à l'épée courte ;
     * c'est la règle.
     */
    private function ambidextrie(Personnage $personnage, EtatPersonnageQuete $etat, ?Objet $arme): bool
    {
        $noeud = $this->capacites->noeud($personnage, 'attaque_supplementaire_arme');
        $armes = (array) ($noeud?->effet['armes'] ?? []);

        // BANDOULIÈRE : « you are always considered to be armed with a dagger ».
        // C'est ici que la carte compte — la capacité du Rogue exige nommément
        // une dague, et le porteur en a virtuellement une, même s'il tient
        // autre chose en main.
        //
        // ⚠ L'arme EN MAIN se reconnaît par `estArmeDeType()` (errata 2021
        // B2) : la *Lame Fantôme* est une dague, le *Fléau des Orques* une épée
        // courte — sans Bandoulière, un Rogue qui les tient y a droit aussi.
        $armeNommee = array_filter($armes, fn (string $nom) => $this->equipement->estArmeDeType($arme, $nom)) !== [];
        $armeeParLaCarte = $arme !== null
            && ! $armeNommee
            && array_filter($armes, fn (string $nom) => $this->equipement->compteCommeArme($personnage, $nom)) !== [];

        if ($noeud === null || $arme === null
            || (! $armeNommee && ! $armeeParLaCarte)
            || ! $this->capacites->disponible($personnage, $etat, 'attaque_supplementaire_arme')) {
            return false;
        }

        $this->capacites->consommer($personnage, $etat, 'attaque_supplementaire_arme');
        $etat->update(['attaque_supplementaire' => true]);

        return true;
    }

    /**
     * Cœur de la FRAPPE d'un héros contre un monstre : dés effectifs, jet,
     * dégâts, journal, bark.
     *
     * Public et séparé depuis le 2026-08-12, parce qu'il a désormais plusieurs
     * entrées — l'attaque du menu, la Furie du Berserker, sa Frénésie balayée,
     * et sa riposte HORS TOUR (*Représailles*, qui arrive par
     * `MoteurReactions`). Chacune apporte ses dés et son libellé ; aucune ne
     * doit refaire le calcul, sinon le prochain bonus d'attaque ne vaudra que
     * par endroits — c'est exactement le travers que `desDefenseHeros()` vient
     * de corriger côté défense.
     *
     * ⚠ La PORTÉE et la ligne de vue restent à l'appelant : elles n'ont pas le
     * même sens d'un chemin à l'autre (une riposte est au contact par
     * définition, une frappe balayée n'a pas de cible unique à vérifier).
     *
     * @param  int  $desBonus  dés ajoutés par la capacité qui déclenche la frappe
     * @param  Inventaire|null  $ligneArme  arme employée ; `null` = la main droite
     * @param  array<string, mixed>  $meta  clés fusionnées dans le payload (option_id, libelle…)
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    public function frapper(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        Personnage $personnage,
        InstanceMonstre $instance,
        bool $tirADistance = false,
        bool $lancer = false,
        int $desBonus = 0,
        ?Inventaire $ligneArme = null,
        array $meta = [],
        array $acteur = [],
        // ARÈNE, lot T5 : la manœuvre du combattant seul lance « 2 Attack dice », ni plus ni moins — l'arme, les talents
        // et les buffs ne s'y ajoutent pas (`ManoeuvreSolo::DES_ATTAQUE`). Les plafonds (Frayeur, fosse) jouent encore.
        ?int $desImposes = null,
    ): array {
        // INVISIBILITÉ (Spells of Protection, 2026-10-06) : « While invisible,
        // you may not attack. » Posée ICI, au seul choke-point de la frappe
        // (`ResolveurTour::frapper()`, hard rule) : melee, tir, arme lancée,
        // Furie, frappe balayée et techniques du Moine y convergent toutes,
        // donc un seul garde-fou couvre chaque variante sans en oublier une.
        if (($raison = $this->sorts->raisonAttaqueInterdite($personnage)) !== null) {
            throw ValidationException::withMessages(['option_id' => $raison]);
        }

        // GRÉSIL AVEUGLANT : « may not […] make ranged attacks » — tir et arme
        // lancée refusés au choke-point de la frappe.
        if (($tirADistance || $lancer) && $this->sorts->tirInterdit($personnage)) {
            throw ValidationException::withMessages([
                'option_id' => "{$personnage->nom} est aveuglé par le grésil : aucune attaque à distance avant le prochain tour du MJ.",
            ]);
        }

        // VOILE D'OMBRE (*Cloak of Shadows*) : « heroes and monsters on the tile
        // may not … be attacked ». La cible sous le voile est refusée ICI, au même
        // choke-point que l'attaquant — les listes du menu (`ciblesPourArme()`,
        // `ciblesBalayees()`, `Rayon`) la retirent déjà : deux gardes, un seul
        // prédicat (`MoteurOmbre::contientMonstre()`).
        if (app(MoteurOmbre::class)->contientMonstre($quete, $instance)) {
            throw ValidationException::withMessages([
                'option_id' => "{$instance->nomAffiche()} est sous un voile d'ombre : on ne peut pas l'attaquer.",
            ]);
        }

        // PASSIF INTOUCHABLE (Kellar's Keep lot C : « cannot be harmed until it has either moved or attacked a hero » ;
        // Bellthor : « until after it attacks ») : même prédicat que le menu (`MoteurDormants::estIntouchable()`).
        if ($this->dormants->estIntouchable($instance)) {
            throw ValidationException::withMessages([
                'option_id' => "{$instance->nomAffiche()} ne peut pas être blessé pour l'instant.",
            ]);
        }

        // TERROR (Magrian, Rise of the Dread Moon p. 33) : « For the remainder of that hero's turn, Magrian cannot be the
        // target of spells or attacks. » Même prédicat que le menu (`MoteurSorts::terrorisePour()`) : deux gardes, un seul prédicat.
        if ($this->sorts->terrorisePour($instance, $personnage)) {
            throw ValidationException::withMessages([
                'option_id' => "{$instance->nomAffiche()} est terrorisé : {$personnage->nom} ne peut pas le frapper pendant ce tour.",
            ]);
        }

        // ÉVEIL PAR ATTAQUE (Kellar's Keep q. 5 n.B : « until one of the skeletons has been attacked ») : frapper une
        // figure `attaque_du_groupe` éveille toute sa salle, qui jouera au tour suivant du MJ. Annoncé avant le coup.
        // Par le TAMPON d'annonces : le fil en direct se bâtit sur le RÉSULTAT, et un éveil que rien ne rend n'existe qu'à la
        // reconnexion (`TamponAnnonces`, règle « un effet automatique que rien n'annonce est injouable »).
        foreach ($this->dormants->attaqueSubie($quete, $instance) as $fil) {
            app(TamponAnnonces::class)->annoncer($groupe, $fil, $acteur !== [] ? $acteur : ['type' => 'personnage', 'id' => $personnage->id, 'nom' => $personnage->nom]);
        }

        // Par défaut la main droite : riposte, frappe balayée et technique du
        // Moine ne choisissent pas d'arme, elles frappent avec ce qu'on tient.
        $ligneArme ??= $personnage->inventaire()->where('emplacement', 'arme_principale')->with('objet')->first();
        $armePrincipale = $ligneArme?->objet;

        // ARME QUI REFUSE LE CONTACT (Arbalète, arcs, Fronde, Dague de jet magique :
        // `inutilisable_adjacent`) : au contact, le héros FRAPPE À MAINS NUES (René,
        // 2026-10-15) — l'arme reste en main, intacte, pour le prochain tir. Décidé ICI, au
        // seul choke-point de la frappe, par le prédicat que lit déjà le menu
        // (`Objet::interditAuContact()`) : attaque du menu, riposte hors tour et frappe
        // balayée convergent, aucune ne recopie la règle. Tout ce qui suit lit alors
        // `$ligneArme`/`$armePrincipale` à `null` — c'est le profil « mains nues » existant.
        $mainsNuesForcees = ! $tirADistance && ! $lancer && ($armePrincipale?->interditAuContact() ?? false);

        if ($mainsNuesForcees) {
            $ligneArme = null;
            $armePrincipale = null;
        }

        // DÉGUISEMENT (mode classique, lot K6 — *Dread Moon*) : attaquer avec une arme autre que dague, épée courte,
        // hachette ou bâton (ou à mains nues) le fait perdre. Une quête sans la règle n'y entre pas (`deguise` faux).
        app(\App\Partie\Classique\Deguisement::class)->surAttaque($groupe, $etat, $personnage, $armePrincipale);

        // Courage (doc 02 §7) : +2 dés à la PROCHAINE attaque, consommé ici.
        // Le contexte `au_contact` sert aux bonus CONDITIONNELS — la
        // Métamorphose du Druide n'accorde son dé qu'« en attaquant un monstre
        // ADJACENT », donc jamais sur un tir.
        $bonusAttaque = $this->sorts->bonusDes(
            $personnage, 'bonus_des_attaque', $tirADistance ? 'a_distance' : 'au_contact',
        );

        // Frayeur (Dread) : la condition *Apeuré* PLAFONNE l'attaque à 1 dé —
        // « may ONLY USE 1 Attack die » (carte *Fear*). Le plafond s'applique
        // tout en bas, après l'addition des bonus : c'est ce qui le distingue
        // d'un malus, qu'un bonus pouvait annuler. *Esprit brisé* (Choc Mental)
        // plafonne à 0 — « This hero cannot move or attack ».
        $plafondAttaque = $this->dread->plafondDesAttaque($personnage);

        // `bonus_des_attaque` CONDITIONNÉ aux PV bas (Frénésie du barbare, Rage
        // froide du berserker, Coup bas du rogue, Poing de fer du moine) : le
        // bonus vaut tant que les PV de Body sont SOUS la moitié du max
        // (comparaison en entiers, sans arrondi).
        //
        // ⚠ On lit la VALEUR et non la possession : la grille autorise la même
        // mécanique dans deux colonnes, et deux nœuds « +1 dé » font +2. Le
        // critère `condition` est indispensable — sans lui on ramasserait aussi
        // le `bonus_des_attaque` PERMANENT, déjà versé dans `des_attaque`, et
        // on le compterait deux fois.
        $bonusFrenesie = (int) $personnage->pv_body * 2 < (int) $personnage->pv_body_max
            ? $this->talents->valeur($personnage, 'bonus_des_attaque', ['condition' => 'pv_body_sous_moitie'])
            : 0;

        // `bonus_des_attaque_distance` (Tir précis de l'elfe) : sur un tir à
        // distance véritable seulement.
        $bonusTirPrecis = $tirADistance ? $this->talents->valeur($personnage, 'bonus_des_attaque_distance') : 0;

        // FRAPPE OPPORTUNISTE (Rogue) : « ONCE PER TURN, you may throw 1 extra
        // combat die when attacking a monster next to another hero ». Le pendant
        // exact du `tacticien` des monstres, mais côté héros — et il faut un
        // AUTRE héros au contact de la cible, jamais soi-même, sinon tout
        // corps-à-corps le déclencherait.
        //
        // « Once per turn » compte depuis que les capacités par TOUR ont un
        // compteur : sans lui, une seconde frappe dans le même tour (Potion
        // d'héroïsme, Frénésie balayée) reprenait le dé à chaque cible.
        $bonusFlanc = $this->capacites->disponible($personnage, $etat, 'bonus_des_attaque_flanc')
            && $this->cibleFlanqueeParUnHeros($quete, $instance, $personnage) ? 1 : 0;

        if ($bonusFlanc > 0) {
            $this->capacites->consommer($personnage, $etat, 'bonus_des_attaque_flanc');

            // Un talent qui s'active tout seul se VOIT (2026-09-25).
            $noeudFlanc = $this->capacites->noeud($personnage, 'bonus_des_attaque_flanc');

            if ($noeudFlanc !== null) {
                $this->annonces->annoncer($personnage, $noeudFlanc, MotsClesTalent::avantage((array) $noeudFlanc->effet));
            }
        }

        // ---- Talents de la GRILLE, lus par mécanique ------------------------
        //
        // `bonus_des_attaque_contre_tier` (Charge du destrier, chevalier) : le
        // rang se lit dans le CATALOGUE (`monstres.tier`), jamais sur le nom
        // affiché — l'habillage IA rebaptise les créatures, et « Le Noyé de
        // Gorrim » ne dit rien de son rang.
        $noeudTier = $this->talents->noeud($personnage, 'bonus_des_attaque_contre_tier');
        $bonusTier = $noeudTier !== null
            && in_array($instance->monstre?->tier, (array) ($noeudTier->effet['tier'] ?? []), true)
            ? (int) ($noeudTier->effet['valeur'] ?? 0)
            : 0;

        // `bonus_des_attaque_apres_deplacement` (Élan, berserker) : il faut
        // avoir COURU, pas seulement bougé — le seuil est dans l'effet.
        // ⚠ `a_deplace` est la garde qui compte : `deplacement_tour` est fixé
        // dès la GÉNÉRATION du menu (le d6 du tour est lancé là), et
        // `deplacement_restant` vaut alors zéro — un héros parfaitement immobile
        // paraissait donc avoir couru toute son allonge.
        $noeudElan = $this->talents->noeud($personnage, 'bonus_des_attaque_apres_deplacement');
        $casesParcourues = (bool) $etat->a_deplace
            ? max(0, (int) $etat->deplacement_tour - (int) $etat->deplacement_restant)
            : 0;
        $bonusElan = $noeudElan !== null && $casesParcourues >= (int) ($noeudElan->effet['cases'] ?? 3)
            ? (int) ($noeudElan->effet['valeur'] ?? 0)
            : 0;

        // `bonus_des_attaque_allie_adjacent` (Cri de ralliement, chevalier) : le MIROIR côté attaque de la
        // Bannière. Chaque porteur qui se tient au contact de l'attaquant lui donne son dé — jamais à lui-même
        // (`sommeChezLesVoisins()` exclut l'attaquant). Compté ici, dans la même somme que les autres bonus
        // conditionnels, donc écarté en choc comme eux et plafonné par Frayeur.
        $bonusCri = $this->sommeChezLesVoisins($quete, $etat, 'bonus_des_attaque_allie_adjacent');

        // `ignore_defense_monstre` (Flèche perçante, elfe) : le DÉFENSEUR lance
        // moins de dés. Retranché de sa défense plutôt qu'ajouté à l'attaque —
        // un dé d'attaque en plus et un dé de défense en moins n'ont pas la
        // même valeur, et c'est bien la seconde que la carte décrit.
        // ⚠ Lu sur le TALENT *et* sur un BUFF depuis le 2026-09-03 : la Lame
        // Fantôme (« once per quest, your target may not defend themselves as
        // the weapon passes through their armor ») porte la même mécanique par
        // un autre chemin. Un `max` et non une somme — deux sources qui
        // s'additionneraient donneraient un dé de défense négatif.
        //
        // ⚠ Le buff est LIÉ À SON ARME (2026-09-03). La carte dit « when you
        // attack WITH THE DAGGER » : sans ce filtre, activer la Lame Fantôme
        // puis frapper à l'arc annulait quand même la défense de la cible.
        // `frapper()` reçoit déjà la ligne d'inventaire employée — c'est ce qui
        // fait marcher la main gauche et l'arme lancée —, il suffit de la
        // confronter à celle que le buff a mémorisée. ⚠ Comparer l'EXEMPLAIRE
        // et non la catégorie : un héros peut porter deux dagues, et la carte
        // parle de celle-ci.
        $desDefenseIgnores = max(
            $this->talents->valeur($personnage, 'ignore_defense_monstre'),
            $this->sorts->valeurBuffDeLArme($personnage, 'ignore_defense_monstre', $ligneArme?->id),
        );

        // Lame des Esprits : « three combat dice in attack OR four dice against
        // undead creatures such as Skeletons, Zombies and Mummies ». Le bonus
        // remplace la valeur de l'arme, il ne s'y ajoute pas — d'où un max, pas
        // une somme : contre une momie l'arme vaut 4, jamais 3 + 4.
        $desArmeContre = $this->desArmeContre($armePrincipale, $instance);

        // Dés d'attaque : la COLONNE reste la référence — elle porte la classe,
        // l'arme de la main droite, la Forge et les nœuds passifs. Frapper de la
        // MAIN GAUCHE n'y change qu'une chose : la part de l'arme. On échange
        // donc cette part, plutôt que de tout recalculer et de perdre le reste
        // en route (dual-wielding, 2026-08-12).
        $desArme = (int) $personnage->des_attaque;

        // Main gauche, OU mains nues forcées par une arme qui refuse le contact : même échange
        // de la part de l'arme (`desAttaqueAvec(null)` = le profil mains nues, celui d'un héros
        // qui a lancé sa seule arme — aucune seconde valeur à tenir).
        if ($mainsNuesForcees || ($ligneArme !== null && $ligneArme->emplacement === 'arme_secondaire')) {
            $mainDroite = $personnage->inventaire()
                ->where('emplacement', 'arme_principale')->with('objet')->first();

            $desArme += $this->equipement->desAttaqueAvec($personnage, $ligneArme)
                - $this->equipement->desAttaqueAvec($personnage, $mainDroite);
        }

        // GIRDLE OF MIGHT : « non-ranged weapon attacks ». `desAttaqueAvec()` a
        // compté le dé pour toute arme qui n'est pas à distance, jetée comprise ;
        // un LANCER est une attaque à distance, il le rend (même prédicat).
        if ($lancer && $ligneArme !== null) {
            $desArme -= $this->equipement->bonusAuContact($personnage, $ligneArme);
        }

        // ÉTAT DE CHOC (*Against the Ogre Horde* p. 9, René 2026-10-01) :
        // « can only roll [...] 1 Attack [...] die. Armor, weapons, and
        // artifacts do not increase the Attack [...] dice while a hero is at
        // 0 Mind Points. The creature's Attack [...] dice can be temporarily
        // increased by some spells and spell scrolls. » Un héros en choc
        // ignore donc la classe, l'arme (+ Forge, + artefact), ET les talents
        // passifs — `$desArme`, `$desArmeContre`, `$bonusFrenesie`,
        // `$bonusTirPrecis`, `$bonusFlanc`, `$bonusTier`, `$bonusElan` et
        // `$desBonus` (Furie, Force de la Montagne : des dés gagnés par une
        // CAPACITÉ active, pas un sort) sont tous écartés — seul
        // `$bonusAttaque`, qui ne lit QUE les buffs de sort
        // (`MoteurSorts::bonusDes()`), traverse le plafond, exactement ce que
        // « some spells and spell scrolls » excepte.
        //
        // ⚠ Lu ICI, au moment du jet, jamais sur une colonne : `pv_mind` varie
        // en cours de quête sans jamais redéclencher `Equipement::recalculerCombat()`
        // (qui ne tourne qu'à l'équipement), donc le plafond ne peut pas être
        // figé sur `des_attaque` — `Personnage::estEnChoc()` est le seul
        // point de passage correct.
        // FAVEUR « Weapon Expert » (Hopekins Rest, Wizards of Morcar) : +1 dé
        // avec le type d'arme choisi par le héros — même famille que les
        // tags de maîtrise (`$desArme`/Forge), donc écarté EN CHOC comme eux.
        $bonusArmeExperte = $this->faveurs->bonusArmeExperte($personnage, $armePrincipale);
        // Mode classique (lot E2, *First Light* q. 9) : entré dans une salle par une porte secrète ce tour-ci, un dé de plus.
        $desBonus += \App\Partie\Classique\EntreeParPorteSecrete::bonus($etat);

        $desAttaqueEffectifs = $personnage->estEnChoc()
            ? max(0, 1 + $bonusAttaque)
            : max(0, max($desArme, $desArmeContre)
                + $bonusAttaque + $bonusFrenesie + $bonusTirPrecis + $bonusFlanc
                + $bonusTier + $bonusElan + $bonusCri + $desBonus + $bonusArmeExperte);

        if ($desImposes !== null) {
            $desAttaqueEffectifs = $desImposes;
        }

        // FOSSE LONGUE (*The Mage of the Mirror* p. 6) : « While in the pit, the hero rolls one less combat die when attacking
        // or defending (but never less than one die). » Le malus se lit ICI, au point de passage de TOUTE frappe du héros (attaque
        // du menu, Furie, frappe balayée, riposte) ; `appliquerMalus()` tient le plancher d'un dé. Il précède le plafond de Frayeur.
        $desAttaqueEffectifs = MoteurFosseLongue::appliquerMalus(
            $desAttaqueEffectifs, MoteurFosseLongue::malusDesCombat($etat),
        );

        // OBSCURITÉ MAGIQUE (mode classique, lot K6 — *The Crypt of Perpetual Darkness* q. 10) : −2 dés aux deux premières
        // attaques d'un héros qui ne voit pas dans le noir, jamais moins d'un dé. Une quête sans la règle n'y entre pas.
        $obscurite = app(\App\Partie\Classique\ObscuriteMagique::class);
        $malusObscurite = $obscurite->malus($quete, $etat, $personnage);
        if ($malusObscurite > 0) {
            $desAttaqueEffectifs = MoteurFosseLongue::appliquerMalus($desAttaqueEffectifs, $malusObscurite);
            $obscurite->compter($etat);
            $meta['obscurite'] = $malusObscurite;
        }

        // SALLE TÉNÉBREUSE (mode classique, lot E2 — *Wizards of Morcar* q. 4 B) : −2 dés au héros qui frappe depuis la salle.
        $malusTenebres = \App\Partie\Classique\SalleTenebreuse::malusHeros($personnage);
        if ($malusTenebres > 0) {
            $desAttaqueEffectifs = MoteurFosseLongue::appliquerMalus($desAttaqueEffectifs, $malusTenebres);
            $meta['tenebres'] = $malusTenebres;
        }

        // BROUILLARD VIVANT (mode classique, lot E2 — *The Frozen Horror* q. 7 D) : un dé d'abord ; seul le bouclier blanc
        // voit le vrai monstre, sinon l'attaque frappe un leurre et se perd (zéro dé). `Classique\BrouillardVivant`.
        $brouillard = app(\App\Partie\Classique\BrouillardVivant::class)->detourne($quete, $instance);
        if ($brouillard !== null) {
            $meta['brouillard'] = $brouillard;
            if ($brouillard['leurre']) {
                $desAttaqueEffectifs = 0;
            }
        }

        // REDDITION (mode classique, lot E2 — *The Frozen Horror* q. 1 B : « If the Barbarian moves next to the
        // Crossbowman and attacks, the Crossbowman surrenders immediately, offering their crossbow in exchange for their
        // life. The Crossbowman then runs away. ») : profil d'auteur `se_rend {objet?}`, au CONTACT seulement. L'attaque ne
        // blesse pas ; la figure quitte le plateau (comme l'effet `retirer`) et laisse son objet à l'attaquant.
        $seRend = data_get($instance->habillage, 'profil_quete.se_rend');
        if (is_array($seRend) && ! $tirADistance && ! $lancer && $instance->etat === 'actif') {
            $desAttaqueEffectifs = 0;
            $laisse = null;
            $objet = app(\App\Partie\Classique\CatalogueConstructeur::class)->index('objets')[(string) ($seRend['objet'] ?? '')] ?? null;
            if ($objet !== null) {
                RangementObjet::ranger($objet, (int) $personnage->id, 1);
                $laisse = $objet->nom;
            }
            $meta['reddition_auteur'] = ['nom' => $instance->nomAffiche(), 'objet' => $laisse];
            $instance->update(['etat' => 'vaincu', 'position_x' => null, 'position_y' => null,
                'habillage' => [...(array) $instance->habillage, 'retire' => true]]);
        }

        // ⚠ Le plafond s'applique EN DERNIER, sur le total. Un malus s'ajoutait
        // à la somme et pouvait être compensé par un bonus ; un plafond, non —
        // c'est toute la différence entre « −1 dé » et « au plus 1 dé », et
        // c'est ce que la carte de *Fear* écrit.
        if ($plafondAttaque !== null) {
            $desAttaqueEffectifs = min($desAttaqueEffectifs, $plafondAttaque);
        }

        // Dague de jet magique : « This weapon ALWAYS inflicts one Body Point of
        // damage. » Aucun jet, aucune défense — le seul cas du jeu où l'attaque
        // ne passe pas par les dés. Traité avant `Combat` plutôt qu'à travers
        // lui : y faire entrer un « toujours N » obligerait le moteur de combat
        // à connaître l'équipement, qu'il ignore par construction.
        $degatsFixes = (int) ($armePrincipale?->effet['degats_fixes'] ?? 0);

        // Arc elfique de Vindication — ARBITRAGE DE RENÉ (2026-09-16), qui
        // remplace la mort instantanée de la carte : « Inflige automatiquement 3
        // de dommages par flèche sauf si un bouclier noir est tiré sur un dé. 4
        // flèches, après l'arc est détruit. » Aucun jet d'attaque, aucune
        // défense : UN dé de combat pour la cible, et seul le bouclier noir
        // arrête la flèche. La quatrième flèche partie, l'arc se brise
        // (`MoteurCharges::consommer()`) — il n'y a plus d'« arc ordinaire ».
        $fleche = $this->flecheDeVindication($ligneArme);

        if ($fleche !== null) {
            $face = FaceDeCombat::depuisD6($this->des->d6());
            $arretee = $face === FaceDeCombat::BouclierNoir;
            $pvAvant = (int) $instance->pv_body;
            // Immunités du coup (même règle que la frappe ordinaire, plus bas) : une flèche qui ne blesse pas
            // la créature n'entame rien — elle se lit tout de même, annoncée.
            $sansEffet = $this->immuniteDuCoup($instance, $fleche->objet);
            $degats = $arretee || $sansEffet !== null
                ? 0
                : min($pvAvant, (int) ($fleche->objet?->effet[MotsClesEquipement::DEGATS_SAUF_BOUCLIER_NOIR] ?? 0));

            // UNIQUE point de passage de la mort d'un monstre — un monstre à
            // PHASES n'y meurt pas, il adopte la forme suivante. `$personnage`
            // en 5e argument : FAVEUR « Peacekeeper » si cette flèche achève
            // réellement la cible (chemin resté muet jusqu'au 2026-10-08).
            $resultatMort = $this->degats->infligerAMonstre($instance, $degats, MoteurDegats::SOURCE_ATTAQUE_HEROS, [
                'arme' => 'Arc elfique de Vindication',
            ], $personnage);
            $pvApres = $resultatMort['pv_body'];

            $payload = $this->payloadVindication($meta, $instance, $face, $resultatMort['degats'], $pvApres, $fleche);
            $payload['changement_phase'] = $resultatMort['changement_phase'];
            $payload['reaction_monstre'] = $resultatMort['reaction'];
            $payload['reddition_monstre'] = $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null;
            $payload['sans_effet'] = $sansEffet;
            $payload['arme_brisee'] = $sansEffet === self::SANS_EFFET_INVULNERABLE
                ? $this->briserArmeFrappante($instance, $personnage, $fleche, $fleche->objet)
                : null;

            $this->sorts->expirerBuffs($personnage, DureeEffet::PROCHAINE_ATTAQUE);
            $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_ENDORMI);
            Journal::ajouter($groupe, 'combat', $payload, $acteur);

            // Une arme brisée par une statue a déjà quitté l'inventaire : rien à décompter.
            if ($fleche->exists) {
                $this->charges->detruireSiEpuise($fleche);
            }

            // Une flèche arrêtée est un raté, une flèche qui blesse sans
            // abattre (ou qui déclenche un changement de phase) est une
            // touche — seule la mort pour de vrai reste « mort ».
            $this->diffuserBark($groupe, $instance, match (true) {
                $arretee => 'rate',
                $resultatMort['vaincu'] => 'mort',
                default => 'touche',
            });

            // LE MÉTÉORE : l'arme à vindication est une attaque de héros comme les autres.
            $this->meteoreDu($instance, $personnage);

            return $payload;
        }

        // Éthéré (Rise of the Dread Moon) : « une attaque de héros ne les touche
        // que sur un bouclier noir (au lieu d'un crâne), **sauf via sort ou
        // artefact** ». L'exception est prise au mot : une arme `unique` — un
        // artefact — frappe normalement, et les sorts passent par un tout autre
        // chemin (`sortDegats`), donc ne sont pas concernés ici.
        $ethere = $this->dread->aCapacite($instance, 'ethere')
            && ($armePrincipale?->rarete ?? null) !== 'unique';

        // DÉTOURNEMENT (*Deflect* de Gruzbella, clé `redirige_attaque`, Against the Ogre Horde p. 25) : « Use when Gruzbella would be the target
        // of an attack. You can instead direct the attack to any one hero in Gruzbella's surrounding 10 squares. » Décidé
        // ICI, avant le jet et avant toute défense (politique écrite dans `ReactionsMj::deflechirAttaque()`) : le coup
        // part vers le héros désigné, qui répond avec SA défense — le chemin de la Domination, `frapperUnHeros()`. La
        // frappe s'achève comme une frappe ordinaire (buffs consommés, météore, arme lancée, journal), sauf que la figure
        // ne reçoit rien : elle n'a pas été touchée, donc elle ne se réveille pas et ne saigne pas.
        if (($detournee = $this->reactionsMj->deflechirAttaque($quete, $instance, $personnage, $desAttaqueEffectifs)) !== null) {
            $corps = app(HerosJoueParLeMj::class)->frapperUnHeros(
                $personnage,
                $detournee->personnage,
                $detournee,
                ['detournee_de' => $instance->nomAffiche()],
                null,
                $tirADistance,
                $desAttaqueEffectifs,
            );

            $this->sorts->expirerBuffs($personnage, DureeEffet::PROCHAINE_ATTAQUE);

            $payload = [
                'type' => 'attaque',
                ...$corps,
                'detournee_de' => ['instance_id' => (int) $instance->id, 'nom' => $instance->nomAffiche()],
                'reaction_monstre' => \App\Engine\MotsClesReactionMj::REDIRIGE_ATTAQUE,
                ...$meta,
            ];

            if ($lancer) {
                $payload['lancer'] = $this->consommerArmeLancee($personnage, $ligneArme);
            }

            Journal::ajouter($groupe, 'combat', $payload, $acteur);
            $this->meteoreDu($instance, $personnage);

            return $payload;
        }

        $relanceFace = $this->relanceParFace($armePrincipale, $meta);

        // Cruelle (Forge) : « Relance 1 dé d'attaque raté, 1×/combat ». Lue
        // sur l'EXEMPLAIRE employé (`$ligneArme`), jamais un buff du héros —
        // même raison que la Serre du Corbeau. `Equipement::relanceCruelle()`
        // CONSOMME la fenêtre au passage, dès qu'elle est accordée : calculé
        // une seule fois, ici, avant l'appel qui la dépense réellement.
        $relanceCruelle = $this->equipement->relanceCruelle($etat, $ligneArme);

        // VISION DU FUTUR (2026-10-08) : cette frappe peut être SUSPENDUE entre son
        // jet et son application. `$imposee` = le jet que le joueur a DÉJÀ vu, à
        // rejouer tel quel (refus, délai) ou dont seule la volée du héros est
        // relancée (`faces_attaque: null`, acceptation). Le rang aligne les jets
        // quand une action en compte plusieurs (frappe balayée).
        $suspensible = $this->herosEnJet === (int) $personnage->id && $degatsFixes === 0;
        $rang = 0;
        $imposee = null;

        if ($suspensible) {
            $rang = $this->rangFrappe++;
            $imposee = $this->attaquesImposees[$rang] ?? null;
        }

        $resultat = $degatsFixes > 0
            ? ResultatAttaque::sansJet($degatsFixes, (int) $instance->pv_body)
            : (new Combat($this->des))->resoudreAttaque(
                desAttaque: $desAttaqueEffectifs,
                desDefense: max(0, $instance->defenseEffective() - $desDefenseIgnores),
                typeDefenseur: TypeFigurine::Monstre,
                pvBodyDefenseur: (int) $instance->pv_body,
                // Potion de bataille : « It allows you 1 reroll of your Attack
                // dice ». Le calcul existait pour le nœud *Coup puissant* ; la
                // carte ne fait qu'ouvrir un second déclencheur sur le même.
                // ⚠ Un NOMBRE depuis le 2026-09-03, plus un booléen. Le talent et
                // la potion relancent toute la volée — leurs textes le disent
                // (« relance chaque dé raté », « 1 reroll of your Attack dice »)
                // — quand la Longue épée de Fortune n'en offre QU'UN. Le booléen
                // les confondait, et l'épée relançait jusqu'à trois dés.
                // ⚠ Un `max()`, pas un `? :` : Cruelle est une TROISIÈME source,
                // qui doit s'ajouter aux deux premières plutôt que les écraser —
                // sans effet observable quand le talent est déjà à PHP_INT_MAX.
                relanceDesAttaqueRatee: max(
                    $this->talents->a($personnage, 'relance_des_attaque_rates') ? PHP_INT_MAX : 0,
                    $this->sorts->valeurBuffDeLArme($personnage, 'relance_des_attaque', $ligneArme?->id, PHP_INT_MAX),
                    $relanceCruelle,
                ),
                defenseurEthere: $ethere,
                // SERRE DU CORBEAU : « When using this dagger […] you may reroll
                // any 1 Attack die that lands on a black shield. »
                //
                // ⚠ Lue sur l'EFFET DE L'ARME EMPLOYÉE, pas sur un buff du
                // héros : la carte dit « when using this dagger », et
                // `$ligneArme` est précisément l'exemplaire dont on frappe —
                // main droite, main gauche ou arme lancée. Un buff sur le héros
                // aurait suivi l'arc et l'épée, la faute même que la Lame
                // Fantôme a coûté.
                relanceFaceAttaque: $relanceFace['face'],
                relanceFaceMaximum: $relanceFace['nombre'],
                facesAttaqueImposees: self::facesDepuis($imposee['faces_attaque'] ?? null),
                facesDefenseImposees: self::facesDepuis($imposee['faces_defense'] ?? null),
            );

        // VISION DU FUTUR : le jet est tombé, RIEN n'est encore appliqué. Si le
        // héros connaît le sort et ne l'a pas encore dépensé, on s'arrête ICI —
        // l'action entière est annulée (`resoudre()`) et rejouée à la réponse.
        // Avant la Malédiction de l'Oracle et les modificateurs qui suivent : ils
        // s'appliquent au résultat RETENU, qu'il vienne d'être relancé ou non.
        if ($suspensible && $imposee === null
            && app(MoteurReactions::class)->visionDuFutur($personnage) !== null) {
            $jetVu = $resultat->pourJournal();

            throw new JetEnAttente(
                ReactionEffet::JET_ATTAQUE, $rang,
                $jetVu['faces_attaque'], $jetVu['faces_defense'],
                [
                    'cible' => $instance->nomAffiche(),
                    'touches' => $resultat->touches,
                    'boucliers' => $resultat->boucliers,
                    'degats' => $resultat->degats,
                    'face_touchante' => $jetVu['face_touchante'],
                    'face_defensive' => $jetVu['face_defensive'],
                ],
            );
        }

        // TROPHÉES D'ARÈNE (lot T4, F9528 p. 14) — les tuiles de COMBAT, « after rolling combat dice ». Le héros voit son
        // jet et décide (offre suspendue, comme la Vision du futur) ; Zargon, lui, ajoute un bouclier noir dès que le coup
        // blesse sa figure (décision de René, 2026-11-09). Le jet RETENU est ensuite recompté avec ces faces en plus.
        if ($degatsFixes === 0 && $groupe->estEnTournoi()) {
            $trophees = app(\App\Partie\Arene\TropheesArene::class);
            $pvCible = (int) $instance->pv_body;
            $touchesBonus = (int) ($imposee['touches_bonus'] ?? 0);

            if ($suspensible && $imposee === null) {
                $tuile = $trophees->tuileUtile($quete, \App\Partie\Arene\TropheesArene::CHALLENGER, \App\Partie\Arene\TropheesArene::CRANES,
                    fn (int $n) => $resultat->degats < $pvCible && $resultat->touches + $n > $resultat->boucliers);

                if ($tuile !== null) {
                    $jetVu = $resultat->pourJournal();

                    throw new JetEnAttente(
                        ReactionEffet::JET_ATTAQUE, $rang,
                        $jetVu['faces_attaque'], $jetVu['faces_defense'],
                        [
                            'cible' => $instance->nomAffiche(),
                            'touches' => $resultat->touches,
                            'boucliers' => $resultat->boucliers,
                            'degats' => $resultat->degats,
                            'face_touchante' => $jetVu['face_touchante'],
                            'face_defensive' => $jetVu['face_defensive'],
                        ],
                        $tuile,
                    );
                }
            }

            $boucliersBonus = $trophees->boucliersDuDefender(
                $groupe, $quete, $instance->nomAffiche(), max(0, $resultat->touches + $touchesBonus - $resultat->boucliers),
            );

            if ($touchesBonus > 0 || $boucliersBonus > 0) {
                $resultat = (new Combat($this->des))->resoudreAttaque(
                    desAttaque: count($resultat->facesAttaque),
                    desDefense: count($resultat->facesDefense),
                    typeDefenseur: TypeFigurine::Monstre,
                    pvBodyDefenseur: $pvCible,
                    defenseurEthere: $ethere,
                    facesAttaqueImposees: $resultat->facesAttaque,
                    facesDefenseImposees: $resultat->facesDefense,
                    touchesBonus: $touchesBonus,
                    boucliersBonus: $boucliersBonus,
                );
            }
        }

        // MALÉDICTION DE L'ORACLE (First Light, FL-Q p. 6, lot C) : Zargon,
        // MOTEUR et non IA, force une fois par quête la relance COMPLÈTE de
        // l'échange et garde le résultat le pire pour le héros — ici, le
        // moins de dégâts infligés au monstre. Inséré AVANT tout
        // post-traitement (Perforante, force glaciale) : ces bonus
        // s'appliquent au résultat RETENU, exactement comme ils l'auraient
        // fait sur un jet ordinaire.
        $maledictionOracle = $this->oracle->appliquerSiMaudit(
            $resultat, false, $desAttaqueEffectifs,
            max(0, $instance->defenseEffective() - $desDefenseIgnores),
            $personnage, $etat, $this->des,
        );
        $resultat = $maledictionOracle['resultat'];

        // Perforante (Forge) : « Annule 1 bouclier de la défense de la
        // cible » — sur les boucliers RÉELLEMENT obtenus, jamais un dé de
        // défense en moins avant le jet (`$desDefenseIgnores`, plus haut).
        // Sans effet si l'arme ne la porte pas ou si la cible n'a obtenu
        // aucun bouclier — `min()` avec le vrai compte pour l'annonce, la
        // fabrique elle-même est déjà tolérante à un nombre trop grand.
        $boucliersAnnules = min(
            (int) ($this->equipement->effetForge($ligneArme, MotsClesEquipement::ANNULE_BOUCLIERS_DEFENSE) ?? 0),
            $resultat->boucliers,
        );

        if ($boucliersAnnules > 0) {
            $resultat = $resultat->avecBouclierAnnule($boucliersAnnules);
        }

        // UN BOUCLIER NOIR PARE TOUT (mode classique, lot E2 — *Wizards of Morcar* q. 2 A : « When these Golems defend, one black
        // shield rolled blocks all hits ») : capacité de profil `bouclier_noir_pare_tout`, lue sur le jet RETENU.
        if ($resultat->boucliers > 0 && $resultat->degats > 0 && $instance->aCapacite('bouclier_noir_pare_tout')) {
            $resultat = $resultat->avecDegatsSupprimes();
            $meta['bouclier_noir_pare_tout'] = true;
        }

        // Potion de force glaciale (Barbare) : « their next attack causes twice
        // as many Body Points of damage as are rolled ».
        //
        // ⚠ Passe par la fabrique et jamais par une multiplication sur place :
        // `pvBodyApres` est relu cinq fois plus bas (écriture, mort de la
        // cible, regain de sort, bark, payload), et deux vérités s'y
        // contrediraient.
        $multiplicateur = $this->sorts->multiplicateurDegats($personnage);

        if ($multiplicateur > 1) {
            $resultat = $resultat->avecDegatsMultiplies($multiplicateur);
        }

        // Le héros vient de frapper : les buffs déclarés `prochaine_attaque`
        // (Courage, Potion de force) sont consommés — quel que soit le résultat,
        // c'est bien l'attaque qui les dépense. Ceux qui durent le combat
        // (Potion de rage) survivent, ce que l'ancien `consommerBuffs` sur la
        // clé d'effet ne savait pas distinguer.
        $this->sorts->expirerBuffs($personnage, DureeEffet::PROCHAINE_ATTAQUE);

        // IMMUNITÉS DU COUP (`MotsClesAdversaires::VULNERABLE_UNIQUEMENT_A`, `INVULNERABLE_CASSE_ARME`) : une source
        // qui ne blesse pas ne fait AUCUN dégât — le jet a eu lieu et se lit, le coup n'entame rien, et c'est
        // annoncé (`sans_effet`). Une créature invulnérable brise en plus l'arme employée, sauf si elle est exemptée.
        $sansEffet = $this->immuniteDuCoup($instance, $armePrincipale);
        $armeBrisee = null;

        if ($sansEffet !== null) {
            $resultat = $resultat->avecDegatsSupprimes();
            $armeBrisee = $sansEffet === self::SANS_EFFET_INVULNERABLE
                ? $this->briserArmeFrappante($instance, $personnage, $ligneArme, $armePrincipale)
                : null;
        }

        // UNIQUE point de passage de la mort d'un monstre — un monstre à
        // PHASES n'y meurt pas, il adopte la forme suivante. `$personnage`
        // en 5e argument : FAVEUR « Peacekeeper » lue LÀ (2026-10-08),
        // jamais plus par un second appel ici — voir MoteurDegats.
        $resultatMort = $this->degats->infligerAMonstre(
            $instance, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_HEROS,
            ['arme' => $armePrincipale?->nom], $personnage,
        );

        // Une attaque réveille un monstre endormi (Sommeil, doc 02 §7).
        $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_ENDORMI);

        // Modificateurs de jet SANS événement propre (groupe 3, 2026-09-25) :
        // pas de popup — un popup à chaque coup serait du bruit —, mais le jet
        // qu'ils ont modifié porte `modificateurs`, recopié par JournalCombat
        // dans `des` et affiché par JetDes.vue sous la volée.
        $modificateurs = [];

        if ($bonusFrenesie > 0) {
            $noeudFrenesie = $this->talents->noeud($personnage, 'bonus_des_attaque', ['condition' => 'pv_body_sous_moitie']);

            if ($noeudFrenesie !== null) {
                $modificateurs[] = ['source' => $noeudFrenesie->nom, 'valeur' => $bonusFrenesie, 'sur' => 'attaque'];
            }
        }

        if ($bonusTirPrecis > 0) {
            $noeudTirPrecis = $this->talents->noeud($personnage, 'bonus_des_attaque_distance');

            if ($noeudTirPrecis !== null) {
                $modificateurs[] = ['source' => $noeudTirPrecis->nom, 'valeur' => $bonusTirPrecis, 'sur' => 'attaque'];
            }
        }

        if ($bonusTier > 0 && $noeudTier !== null) {
            $modificateurs[] = ['source' => $noeudTier->nom, 'valeur' => $bonusTier, 'sur' => 'attaque'];
        }

        if ($bonusElan > 0 && $noeudElan !== null) {
            $modificateurs[] = ['source' => $noeudElan->nom, 'valeur' => $bonusElan, 'sur' => 'attaque'];
        }

        // Cri de ralliement : chaque porteur voisin est NOMMÉ, comme la Bannière le fait côté défense.
        foreach ($this->detailChezLesVoisins($quete, $etat, 'bonus_des_attaque_allie_adjacent') as $entree) {
            $modificateurs[] = ['source' => $entree['nom'], 'valeur' => $entree['valeur'], 'sur' => 'attaque'];
        }

        // ⚠ `ignore_defense_monstre` a DEUX sources possibles (talent, buff
        // d'arme) fondues par `max()` plus haut — on ne nomme le talent que
        // s'il est bien LUI qui a fixé la valeur appliquée, jamais quand un
        // buff plus généreux l'a dépassé (la Lame Fantôme n'est pas un talent).
        $noeudIgnoreDefense = $this->talents->noeud($personnage, 'ignore_defense_monstre');

        if ($noeudIgnoreDefense !== null) {
            $valeurTalentIgnoreDefense = (int) ($noeudIgnoreDefense->effet['valeur'] ?? 0);

            if ($valeurTalentIgnoreDefense > 0 && $valeurTalentIgnoreDefense === $desDefenseIgnores) {
                $modificateurs[] = ['source' => $noeudIgnoreDefense->nom, 'valeur' => -$valeurTalentIgnoreDefense, 'sur' => 'defense'];
            }
        }

        $payload = [
            'type' => 'attaque',
            'bonus_des_attaque' => $bonusAttaque,
            'plafond_attaque' => $plafondAttaque,
            'bonus_frenesie' => $bonusFrenesie,
            'bonus_tir_precis' => $bonusTirPrecis,
            'bonus_flanc' => $bonusFlanc,
            'bonus_tier' => $bonusTier,
            'bonus_elan' => $bonusElan,
            'defense_ignoree' => $desDefenseIgnores,
            // Forge du Nain : un effet automatique que rien n'annonce est
            // injouable — toujours présents (même à 0), comme leurs voisins
            // ci-dessus, pour que le fil de combat (JournalCombat) sache dire
            // ce qui vient de jouer sans deviner une clé absente.
            'boucliers_annules' => $boucliersAnnules,
            'cruelle_relance' => $relanceCruelle,
            'portee' => $tirADistance ? 'distance' : 'corps_a_corps',
            'cible_etheree' => $ethere,
            'des_attaque_effectifs' => $desAttaqueEffectifs,
            // Malédiction de l'Oracle : `null` tant qu'elle n'a pas joué —
            // un effet automatique que rien n'annonce est injouable.
            'malediction_oracle' => $maledictionOracle['detail'],
            'cible' => [
                'instance_id' => $instance->id,
                'nom' => $instance->nomAffiche(),
            ],
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $resultat->degats,
            'pv_body_apres' => $resultatMort['pv_body'],
            'cible_vaincue' => $resultatMort['vaincu'],
            // Coup SANS EFFET (`source` : l'arme ne blesse pas cette créature ; `invulnerable` : aucune arme ne
            // la blesse) et l'arme qu'il a brisée. `null` sinon : un effet automatique que rien n'annonce est
            // injouable.
            'sans_effet' => $sansEffet,
            'arme_brisee' => $armeBrisee,
            // Changement de phase (chantier 2026-10-04) : `null` tant qu'elle
            // n'a pas changé de forme — un effet automatique que rien
            // n'annonce est injouable.
            'changement_phase' => $resultatMort['changement_phase'],
            'reaction_monstre' => $resultatMort['reaction'],
            'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
            // Sort RÉACTIF d'un Sorcier (Raise the Dead) déclenché par cette mort.
            'reaction_dread' => $resultatMort['reaction_dread'] ?? null,
            ...$resultat->pourJournal(),
            ...($modificateurs !== [] ? ['modificateurs' => $modificateurs] : []),
            // En dernier : l'appelant nomme sa frappe (option_id, libellé,
            // « furie »…) et doit pouvoir écraser les valeurs par défaut.
            ...$meta,
        ];

        // `relance_des_attaque_rates` (Coup puissant, Bras d'acier, Coup
        // sauvage) : actif qui part seul — un talent qui ne joue pas n'émet
        // pas de popup, donc seulement quand un dé a RÉELLEMENT été relancé
        // (voir `ResultatAttaque::$relancesAttaqueRatee`, jamais la simple
        // possession du talent).
        if ($resultat->relancesAttaqueRatee > 0) {
            $noeudRelance = $this->talents->noeud($personnage, 'relance_des_attaque_rates');

            if ($noeudRelance !== null) {
                $n = $resultat->relancesAttaqueRatee;
                $this->annonces->annoncer($personnage, $noeudRelance,
                    $n > 1 ? "relance {$n} dés d'attaque ratés" : "relance {$n} dé d'attaque raté");
            }
        }

        // *Demonform* : « Regain this spell when you reduce a monster's Body
        // Points to zero » — c'est l'ABATTEUR qui recharge, pas le groupe.
        // ⚠ Le coup qui ouvre un CHANGEMENT DE PHASE compte aussi : c'est bien
        // ce coup-là qui a amené le Body à zéro, même si le monstre à phases
        // ne meurt pas pour autant (`infligerAMonstre()`, 2026-10-04).
        if ($resultatMort['vaincu'] || $resultatMort['changement_phase'] !== null) {
            $this->sorts->regagnerSorts($personnage, RegainEffet::MONSTRE_VAINCU);
        }

        // `inflige_condition_sur_touche` (Lame vénéneuse, rogue) : seulement si
        // le coup a réellement ENTAMÉ la cible — un coup paré n'empoisonne rien.
        $noeudCondition = $this->talents->noeud($personnage, 'inflige_condition_sur_touche');

        if ($noeudCondition !== null && $resultat->degats > 0) {
            $cle = (string) ($noeudCondition->effet['condition_monstre'] ?? '');

            if (in_array($cle, MoteurSorts::CONDITIONS_MONSTRE, true)) {
                // ⚠ Le talent porte SA durée (`effet.duree`) : sans elle, un
                // venin de rang 2 poserait un plafond d'attaque DÉFINITIF sur la
                // créature — la classe de bug que les conditions de monstre
                // viennent justement de solder (2026-08-24).
                $duree = $noeudCondition->effet['duree'] ?? null;

                $this->sorts->poserConditionMonstre($instance, $cle, is_int($duree) ? $duree : null);
                $payload['condition_infligee'] = $cle;
                $payload['condition_duree'] = $duree;

                // Un talent qui s'active tout seul se VOIT (2026-09-25).
                $this->annonces->annoncer($personnage, $noeudCondition, "inflige « {$cle} » au monstre touché");
            }
        }

        // Fléau des Orques : une seconde attaque ce tour si la cible en était un.
        if ($this->accorderSecondeAttaque($armePrincipale, $instance, $etat)) {
            $payload['attaque_supplementaire'] = true;
        }

        // `attaque_supplementaire_apres_kill` (Soif de sang, berserker ; Coup de
        // grâce, rogue) : abattre la cible rouvre le créneau d'action. Une fois
        // par tour — sans le compteur, une chaîne de mises à mort donnerait un
        // tour infini, exactement le trou qu'avait `bonus_des_attaque_flanc`.
        if ($resultatMort['vaincu']
            && ! (bool) $etat->fresh()->attaque_supplementaire
            && $this->talents->disponible($personnage, $etat, 'attaque_supplementaire_apres_kill')) {
            $noeudApresKill = $this->talents->noeud($personnage, 'attaque_supplementaire_apres_kill');
            $this->talents->consommer($personnage, $etat, 'attaque_supplementaire_apres_kill');
            $etat->update(['attaque_supplementaire' => true]);
            $payload['attaque_supplementaire'] = true;

            // Un talent qui s'active tout seul se VOIT (2026-09-25).
            if ($noeudApresKill !== null) {
                $this->annonces->annoncer($personnage, $noeudApresKill, 'attaque de nouveau après avoir abattu sa cible');
            }
        }

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        // Bark d'ambiance du monstre touché (mort / blessé / paré), best-effort.
        // ⚠ `$resultat->degats` (le coup RÉELLEMENT porté par les dés), pas
        // `$resultatMort['degats']` : une Résilience qui absorbe le coup laisse
        // ce dernier à 0 sans que l'attaque ait raté au jet.
        $this->diffuserBark($groupe, $instance,
            $resultatMort['vaincu'] ? 'mort' : ($resultat->degats > 0 ? 'touche' : 'rate'));

        if ($lancer) {
            $payload['lancer'] = $this->consommerArmeLancee($personnage, $ligneArme);
        }

        // LE MÉTÉORE : cette attaque de héros a été RÉSOLUE, qu'elle ait touché ou non (`MoteurMeteore`).
        $this->meteoreDu($instance, $personnage);

        // TROPHÉES D'ARÈNE (lot T4) — la RIPOSTE du Defender (décision de René, 2026-11-09 : il riposte dès qu'il le
        // peut) : la figure blessée par un héros au contact ou en diagonale rend le coup aussitôt, « even if the
        // defending combatant is defeated » (F9528 p. 14).
        if ($resultat->degats > 0 && $groupe->estEnTournoi() && ! $tirADistance && ! $lancer) {
            $riposte = $this->riposteDuDefender($groupe, $quete, $instance->fresh()?->load('monstre') ?? $instance, $etat);

            if ($riposte !== null) {
                $payload['riposte_defender'] = $riposte;
            }
        }

        return $payload;
    }

    /**
     * MODE ARÈNE (lot T4) — la tuile RIPOSTE du Defender, jouée par le moteur : si la figure touchée est au contact (ou
     * en diagonale) de son assaillant et que la réserve du Defender en a une, elle la défausse et frappe aussitôt.
     * L'attaque passe par `resoudreAttaqueMonstre()`, qui la journalise ; le fil en direct la reçoit par le tampon.
     *
     * @return array<string, mixed>|null
     */
    private function riposteDuDefender(Groupe $groupe, Quete $quete, InstanceMonstre $instance, EtatPersonnageQuete $etat): ?array
    {
        $trophees = app(\App\Partie\Arene\TropheesArene::class);

        if (! in_array(\App\Partie\Arene\TropheesArene::RIPOSTE, $trophees->reserve($quete, \App\Partie\Arene\TropheesArene::DEFENDER), true)) {
            return null;
        }

        $e = $instance->monstre?->emprise() ?? ['l' => 1, 'h' => 1];
        $auContact = collect(Grille::cellulesEmprise((int) $instance->position_x, (int) $instance->position_y, $e['l'], $e['h']))
            ->contains(fn (array $c) => Grille::sontAdjacentes($c['x'], $c['y'], (int) $etat->position_x, (int) $etat->position_y, true, carte: $quete->carte));

        if (! $auContact || ! $trophees->defausser($quete, \App\Partie\Arene\TropheesArene::DEFENDER, \App\Partie\Arene\TropheesArene::RIPOSTE)) {
            return null;
        }

        $nom = $instance->nomAffiche();
        $trophees->annoncerCombat($groupe, \App\Partie\Arene\TropheesArene::DEFENDER, $nom, \App\Partie\Arene\TropheesArene::RIPOSTE);

        $coup = $this->resoudreAttaqueMonstre(
            $groupe, $instance, $etat->fresh(), $instance->attaqueEffective(),
            ['type' => 'monstre', 'id' => $instance->id, 'nom' => $nom], $nom,
        );
        app(TamponAnnonces::class)->ajouter($coup);

        return $coup;
    }

    /**
     * Activation d'une technique qui ne se résout pas sur-le-champ mais change
     * la suite du tour — aujourd'hui la seule *Vague Montante*.
     *
     * Gratuite en créneau, et c'est le texte : « Activate this technique on your
     * turn », pas « as an action ». Une technique qui sert à encadrer l'action
     * du tour ne peut pas la dévorer.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreStyle(
        Groupe $groupe,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $mecanique = (string) ($option['parametres']['style'] ?? '');
        $source = $this->styles->sourceActivable($personnage, $etat, $mecanique);

        if ($source === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Technique indisponible : style épuisé, verrouillé, ou déjà activé ce tour.',
            ]);
        }

        $this->styles->depenser($personnage, $etat, $source);
        $this->styles->marquerActive($etat->fresh(), $mecanique);

        $payload = [
            'type' => 'style',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? $source['nom'],
            'style' => $mecanique,
            'technique' => $source['nom'],
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Fait tomber la braise du *Toucher du Brasier* à la fin du tour de la
     * créature, puis l'éteint. `null` s'il n'y en avait pas.
     *
     * ⚠ FAVEUR « Peacekeeper » (2026-10-08) : l'auteur de la braise est relu
     * sur `instances_monstres.degat_differe_personnage_id`, posé par
     * `resoudreDegatDiffere()` — la mise à mort qu'achève la braise crédite
     * donc le héros qui l'a allumée, comme celle du premier point. Une braise
     * sans auteur (colonne nulle, héros supprimé) tombe sans crédit, sans erreur.
     *
     * @return array<string, mixed>|null
     */
    private function consumerBraise(Groupe $groupe, ?InstanceMonstre $instance): ?array
    {
        if ($instance === null || $instance->etat !== 'actif' || (int) $instance->degat_differe <= 0) {
            return null;
        }

        $degats = (int) $instance->degat_differe;

        // L'auteur de la braise (posé par `resoudreDegatDiffere()`) : c'est lui
        // que Peacekeeper crédite si la braise achève la cible.
        $auteur = $instance->degat_differe_personnage_id === null
            ? null
            : Personnage::find($instance->degat_differe_personnage_id);

        // UNIQUE point de passage de la mort d'un monstre — un monstre à
        // PHASES n'y meurt pas, il adopte la forme suivante.
        $resultatMort = $this->degats->infligerAMonstre($instance, $degats, MoteurDegats::SOURCE_ATTAQUE_HEROS, [
            'technique' => 'Toucher du Brasier',
        ], $auteur);
        $instance->update(['degat_differe' => null, 'degat_differe_personnage_id' => null]);

        $payload = [
            'type' => 'braise',
            'monstre' => $instance->nomAffiche(),
            'degats' => $degats,
            'pv_body_apres' => $resultatMort['pv_body'],
            'vaincu' => $resultatMort['vaincu'],
            'changement_phase' => $resultatMort['changement_phase'],
            'reaction_monstre' => $resultatMort['reaction'],
            'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
        ];

        Journal::ajouter($groupe, 'combat', $payload, [
            'type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche(),
        ]);

        $this->diffuserBark($groupe, $instance, $resultatMort['vaincu'] ? 'mort' : 'touche');

        return $payload;
    }

    /**
     * Les huit directions d'un rayon : « This beam may be STRAIGHT OR DIAGONAL ».
     *
     * ⚠ Alias de `Rayon::DIRECTIONS` depuis le 2026-09-04, gardé parce que le
     * menu et les tests le nomment ainsi. L'autorité est dans `Rayon`, avec la
     * géométrie qui va avec.
     *
     * @var array<string, array{0: int, 1: int, 2: string}>
     */
    public const DIRECTIONS_RAYON = Rayon::DIRECTIONS;

    /**
     * ESPRIT ARDENT (Moine, Style du Feu) — « As an action, expel a beam of
     * brilliant energy from your soul's core. This beam may be straight or
     * diagonal and **continues until it meets a wall or closed door**. Each
     * enemy in the beam takes 2 Body Points of damage. »
     *
     * ⚠ Le rayon TRAVERSE les figures : seuls la roche et une porte close
     * l'arrêtent, c'est écrit. Il n'y a donc pas de cible à choisir mais une
     * DIRECTION — et pas de jet : les 2 PV tombent, sans défense, comme un
     * dégât de sort. Le résolveur recalcule la ligne lui-même, le menu ne fait
     * qu'annoncer combien d'ennemis s'y trouvent.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreRayon(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        Personnage $personnage,
        array $option,
        array $acteur,
    ): array {
        $direction = (string) ($option['parametres']['direction'] ?? '');

        if (! isset(self::DIRECTIONS_RAYON[$direction])) {
            throw ValidationException::withMessages(['option_id' => 'Direction de rayon inconnue.']);
        }

        $source = $this->styles->sourceActivable($personnage, $etat, 'rayon');

        if ($source === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Technique indisponible : style épuisé, verrouillé, ou déjà activé ce tour.',
            ]);
        }

        $degats = (int) ($source['effet']['degats'] ?? 2);

        // ⚠ `touchesLesHeros: false` — la carte du Moine dit « each ENEMY in the
        // beam ». Celle de l'Éclair dit « all heroes OR monsters », et c'est la
        // seule différence entre les deux rayons.
        $touches = $this->projeterRayon(
            $groupe, $quete, $etat, $personnage, $direction, $degats,
            touchesLesHeros: false, source: $source['nom'],
        );

        $this->styles->depenser($personnage, $etat, $source);

        $payload = [
            'type' => 'rayon',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? $source['nom'],
            'technique' => $source['nom'],
            'direction' => $direction,
            'degats' => $degats,
            'touches' => $touches,
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * ÉCLAIR (parchemin) — « This spell may be cast in a horizontal, vertical,
     * or diagonal direction. The bolt will travel in a straight line until it
     * strikes a wall or closed door. It inflicts 2 Body Points of damage on all
     * heroes or monsters that stand in its path. »
     *
     * ⚠ Traité comme le second mode du Génie, et pour la même raison : il ne
     * vise pas une FIGURE mais une DIRECTION. Le passer par le garde-fou de
     * ligne de vue exigerait un `cible_id` qu'il ne porte pas.
     *
     * ⚠ TIR AMI assumé et écrit sur la carte : le rayon frappe les compagnons
     * qui se tiennent sur la ligne. C'est l'entrée de menu qui doit prévenir —
     * elle les nomme.
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function rayonDeSort(
        Quete $quete,
        Personnage $lanceur,
        EtatPersonnageQuete $etat,
        Sort $sort,
        array $option,
    ): array {
        $direction = (string) data_get($option, 'parametres.direction', '');

        if (! isset(Rayon::DIRECTIONS[$direction])) {
            throw ValidationException::withMessages(['parametres' => 'Direction de rayon inconnue.']);
        }

        $degats = max(0, (int) data_get($sort->effet, 'degats_fixes', 2));

        $touches = $this->projeterRayon(
            $quete->groupe, $quete, $etat, $lanceur, $direction, $degats,
            touchesLesHeros: true, source: $sort->nom, sortMagique: true, sort: $sort,
        );

        return [
            'rayon' => true,
            'direction' => $direction,
            'degats' => $degats,
            'touches' => $touches,
        ];
    }

    /**
     * Projette le rayon et applique ses dégâts, figure par figure.
     *
     * ⚠ Les dégâts aux HÉROS passent par `MoteurDegats::infligerAHeros()` — le
     * point de passage unique, qui applique les réductions de talent et ouvre
     * les réactions. Écrire `pv_body` ici aurait court-circuité les deux, et un
     * compagnon foudroyé serait tombé sans qu'on lui propose sa potion.
     *
     * ⚠ Source `tir_ami` : c'est bien un sort de héros qui blesse un héros, la
     * même source que la boule de feu mal placée.
     *
     * @return list<array<string, mixed>>
     */
    private function projeterRayon(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        Personnage $lanceur,
        string $direction,
        int $degats,
        bool $touchesLesHeros,
        string $source,
        bool $sortMagique = false,
        ?Sort $sort = null,
        ?\Closure $immuniseAuxSorts = null,
    ): array {
        $touches = [];

        foreach ($this->casesDuRayon($quete, (int) $etat->position_x, (int) $etat->position_y, $direction) as $case) {
            foreach ($this->monstresSur($quete, $case['x'], $case['y']) as $instance) {
                // IMMUNITÉS AUX SORTS (`MoteurSorts::sortRefuseSur()`, l'échelle totale → famille → sources) :
                // le rayon d'un SORT passe sans l'atteindre — pas la technique du Moine, qui n'est pas un
                // sort. Dite dans le résultat (`immunise`), jamais passée sous silence.
                // TERROR (Magrian) : le rayon passe aussi sans elle — `terrorisePour()`, le prédicat du menu.
                // Un SORT DE DREAD lancé par un héros (`$immuniseAuxSorts`, le même prédicat que la zone du MJ,
                // `MoteurDread::monstresDuSort()`) : `Monstre::immuniseAuxSorts()` passe sans la toucher.
                if (($immuniseAuxSorts !== null && $immuniseAuxSorts($instance))
                    || ($sortMagique && $sort !== null && ($this->sorts->sortRefuseSur($instance->immunitesSorts(), $sort)
                    || $this->sorts->terrorisePour($instance, $lanceur)))) {
                    $touches[] = [
                        'type' => 'monstre',
                        'instance_id' => $instance->id,
                        'nom' => $instance->nomAffiche(),
                        'degats' => 0,
                        'vaincu' => false,
                        'immunise' => true,
                    ];

                    continue;
                }

                // UNIQUE point de passage de la mort d'un monstre — un
                // monstre à PHASES n'y meurt pas, il adopte la forme suivante.
                // `$lanceur` en 5e argument : FAVEUR « Peacekeeper » si ce
                // rayon de zone achève réellement la cible (chemin resté
                // muet jusqu'au 2026-10-08).
                $resultatMort = $this->degats->infligerAMonstre(
                    $instance, $degats, MoteurDegats::SOURCE_SORT_HEROS, ['sort' => $source], $lanceur,
                );

                $touches[] = [
                    'type' => 'monstre',
                    'instance_id' => $instance->id,
                    'nom' => $instance->nomAffiche(),
                    'degats' => $degats,
                    'vaincu' => $resultatMort['vaincu'],
                    'changement_phase' => $resultatMort['changement_phase'],
                    'reaction_monstre' => $resultatMort['reaction'],
                    'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
                ];

                $this->diffuserBark($groupe, $instance, $resultatMort['vaincu'] ? 'mort' : 'touche');
            }

            if (! $touchesLesHeros) {
                continue;
            }

            foreach ($quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->with('personnage')->get() as $cible) {
                $heros = $cible->personnage;

                if ($heros === null
                    || (int) $cible->position_x !== $case['x']
                    || (int) $cible->position_y !== $case['y']) {
                    continue;
                }

                $subis = $this->degats->infligerAHeros(
                    $heros, $degats, MoteurDegats::SOURCE_TIR_AMI, ['sort' => $source],
                );
                $this->sorts->reveillerHeros($heros);

                if ((int) $heros->fresh()->pv_body === 0 && $subis > 0) {
                    $cible->update(['tombe' => true]); // C4
                }

                $touches[] = [
                    'type' => 'heros',
                    'personnage_id' => (int) $heros->id,
                    'nom' => $heros->nom,
                    'tir_ami' => true,
                    // ⚠ Relu APRÈS application : un écouteur de
                    // `HerosVaSubirDegats` a pu réduire le coup.
                    'degats' => $subis,
                    'pv_body_apres' => (int) $heros->fresh()->pv_body,
                ];
            }
        }

        return $touches;
    }

    /**
     * Les cases parcourues par un rayon — délègue à `Rayon`, seule autorité
     * depuis que trois lecteurs marchent cette ligne.
     *
     * @return list<array{x: int, y: int}>
     */
    private function casesDuRayon(Quete $quete, int $x, int $y, string $direction): array
    {
        return Rayon::cases($this->grille($quete), $x, $y, $direction);
    }

    /**
     * Monstres actifs et révélés occupant une case (emprise comprise).
     *
     * @return Collection<int, InstanceMonstre>
     */
    private function monstresSur(Quete $quete, int $x, int $y): Collection
    {
        return $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true)
            ->with('monstre')
            ->orderBy('id')
            ->get()
            ->filter(function (InstanceMonstre $i) use ($x, $y) {
                $e = $i->monstre->emprise();

                return $i->position_x !== null
                    && $x >= (int) $i->position_x && $x < (int) $i->position_x + $e['l']
                    && $y >= (int) $i->position_y && $y < (int) $i->position_y + $e['h'];
            });
    }

    /**
     * TOUCHER DU BRASIER (Moine, Style du Feu) — « As an action, inflict 1 Body
     * Point of damage to any one adjacent enemy. The target takes an additional
     * 2 Body Points of damage **at the end of its next turn**. »
     *
     * Le premier dégât différé posé sur un monstre : `instances_monstres.
     * degat_differe`, appliqué et éteint quand la créature a fini de jouer. Le
     * premier point, lui, tombe tout de suite — sans jet, sans défense.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDegatDiffere(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        Personnage $personnage,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $cibleId = (int) ($parametres['cible_id'] ?? 0);
        $legales = array_map(
            static fn ($c) => (int) (is_array($c) ? ($c['id'] ?? 0) : $c),
            (array) ($option['parametres']['cibles'] ?? []),
        );

        if (! in_array($cibleId, $legales, true)) {
            throw ValidationException::withMessages([
                'parametres' => 'Cible invalide : ce monstre ne fait pas partie des cibles proposées.',
            ]);
        }

        $instance = $quete->instancesMonstres()
            ->whereKey($cibleId)->where('etat', 'actif')->where('revele', true)
            ->with('monstre')->first();

        if ($instance === null || ! $this->heroAuContact($instance, (int) $etat->position_x, (int) $etat->position_y)) {
            throw ValidationException::withMessages([
                'option_id' => 'Cible hors de portée : la technique frappe un ennemi ADJACENT.',
            ]);
        }

        $source = $this->styles->sourceActivable($personnage, $etat, 'degat_differe');

        if ($source === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Technique indisponible : style épuisé, verrouillé, ou déjà activé ce tour.',
            ]);
        }

        $immediat = (int) ($source['effet']['immediat'] ?? 1);
        $differe = (int) ($source['effet']['differe'] ?? 2);

        // UNIQUE point de passage de la mort d'un monstre — un monstre à
        // PHASES n'y meurt pas, il adopte la forme suivante (et reste donc
        // une cible valide pour la braise). `$personnage` en 5e argument :
        // FAVEUR « Peacekeeper » si ce premier point (immédiat) achève la
        // cible (chemin resté muet jusqu'au 2026-10-08 — la braise DIFFÉRÉE
        // qui suit, elle, n'a aucun auteur stocké sur l'instance et reste
        // hors de ce chemin, voir `consumerBraise()`).
        $resultatMort = $this->degats->infligerAMonstre($instance, $immediat, MoteurDegats::SOURCE_ATTAQUE_HEROS, [
            'technique' => $source['nom'] ?? 'Toucher du Brasier',
        ], $personnage);

        $instance->update([
            // La braise ne s'allume que sur une créature encore VIVANTE : la
            // poser sur un cadavre la ferait tomber dans le vide. Une
            // créature qui vient de changer de phase reste une cible valide
            // — « toujours le même monstre ».
            'degat_differe' => $resultatMort['vaincu'] ? null : $differe,
            // L'auteur de la braise : `consumerBraise()` le relit pour créditer
            // Peacekeeper si la braise achève la cible à la fin de son tour.
            'degat_differe_personnage_id' => $resultatMort['vaincu'] ? null : $personnage->id,
        ]);

        $this->styles->depenser($personnage, $etat, $source);
        $this->diffuserBark($groupe, $instance, $resultatMort['vaincu'] ? 'mort' : 'touche');

        $payload = [
            'type' => 'degat_differe',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? $source['nom'],
            'technique' => $source['nom'],
            'cible' => ['instance_id' => $instance->id, 'nom' => $instance->nomAffiche()],
            'degats' => $immediat,
            'differe' => $resultatMort['vaincu'] ? 0 : $differe,
            'cible_vaincue' => $resultatMort['vaincu'],
            'changement_phase' => $resultatMort['changement_phase'],
            'reaction_monstre' => $resultatMort['reaction'],
            'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * Épuise le style qui porte cette technique et rend son nom, pour le
     * payload — *Dragon Bondissant*, *Parler à la Pierre*. Lève un 422 plutôt
     * que de laisser passer une technique qu'aucun menu n'aurait proposée.
     */
    private function activerTechnique(Personnage $personnage, EtatPersonnageQuete $etat, string $mecanique): string
    {
        $source = $this->styles->sourceActivable($personnage, $etat, $mecanique);

        if ($source === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Technique indisponible : style épuisé, verrouillé, ou déjà activé ce tour.',
            ]);
        }

        $this->styles->depenser($personnage, $etat, $source);

        return $source['nom'];
    }

    /**
     * FORCE DE LA MONTAGNE (Moine, Style de la Terre) — épuise le style et rend
     * les dés gagnés, ou 0 si l'option ne la demande pas.
     *
     * @param  array<string, mixed>  $option
     */
    private function activerPoingDeMontagne(Personnage $personnage, EtatPersonnageQuete $etat, array $option): int
    {
        if (($option['parametres']['style'] ?? null) !== 'bonus_des_attaque_mains_nues') {
            return 0;
        }

        $source = $this->styles->sourceActivable($personnage, $etat, 'bonus_des_attaque_mains_nues');

        if ($source === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Technique indisponible : style épuisé, verrouillé, ou déjà activé ce tour.',
            ]);
        }

        // « on an UNARMED attack » : l'arme au poing annule la technique — et
        // la dépenser pour rien serait pire que la refuser.
        if ($this->armeEnMain($personnage) !== null) {
            throw ValidationException::withMessages([
                'option_id' => "« {$source['nom']} » ne vaut qu'à MAINS NUES : range ton arme d'abord.",
            ]);
        }

        $this->styles->depenser($personnage, $etat, $source);

        return (int) ($source['effet']['valeur'] ?? 2);
    }

    /**
     * FRÉNÉSIE SANGUINAIRE (Berserker) — « As an action, a single sweeping
     * attack against all monsters adjacent **and diagonal** to you. »
     *
     * Une seule action, plusieurs cibles : chacune se DÉFEND pour son compte,
     * comme au plateau où l'on refait le jet d'attaque contre chaque figurine.
     * Un balayage n'est pas une zone d'effet — c'est une salve de frappes, et
     * elles passent donc toutes par `frapper()`.
     *
     * ⚠ Rien n'est ciblé : la capacité prend TOUT ce qui touche le héros. Il
     * n'y a donc pas de liste blanche à valider, mais l'inverse — le résolveur
     * recalcule lui-même l'entourage, sans faire confiance au menu.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreAttaqueBalayee(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        Personnage $personnage,
        array $option,
        array $acteur,
    ): array {
        // Deux sources pour une même frappe : la *Frénésie sanguinaire* du
        // Berserker et l'*Œil du Cyclone* du Moine (Style de l'Air), qui la
        // porte « unarmed » et de toute façon en diagonale.
        $source = $this->styles->sourceActivable($personnage, $etat, 'attaque_balayee');

        if ($source === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Frappe balayée indisponible : capacité absente, déjà dépensée, ou seuil de PV non atteint.',
            ]);
        }

        $cibles = $this->ciblesBalayees($quete, $etat, (bool) ($source['effet']['diagonales'] ?? true));

        if ($cibles->isEmpty()) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucun monstre au contact : il n\'y a rien à balayer.',
            ]);
        }

        // « Make one UNARMED attack » : l'Œil du Cyclone se frappe à mains nues,
        // ce qui pour le Moine vaut mieux que son arme (fiche « 1* », 2 dés à
        // mains nues). On refuse plutôt que de convertir en silence — le menu ne
        // l'a pas proposé, et frapper à l'épée ne serait pas la technique.
        if (! empty($source['effet']['mains_nues']) && $this->armeEnMain($personnage) !== null) {
            throw ValidationException::withMessages([
                'option_id' => "« {$source['nom']} » se frappe à MAINS NUES : range ton arme d'abord.",
            ]);
        }

        $this->styles->depenser($personnage, $etat, $source);

        $payload = [
            'type' => 'attaque_balayee',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? $source['nom'],
            'capacite' => $source['nom'],
            'cibles' => $cibles->count(),
        ];

        // Annoncé AVANT les frappes : le fil du combat doit dire d'où viennent
        // les trois lignes d'attaque qui suivent.
        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        $frappes = [];

        foreach ($cibles as $instance) {
            $frappes[] = $this->frapper(
                $groupe, $quete, $etat, $personnage, $instance,
                meta: [
                    'option_id' => $option['id'],
                    'libelle' => $source['nom'],
                    'balayee' => true,
                ],
                acteur: $acteur,
            );
        }

        $payload['frappes'] = $frappes;
        $payload['vaincus'] = count(array_filter($frappes, static fn ($f) => ! empty($f['cible_vaincue'])));

        return $payload;
    }

    /**
     * L'arme en main principale, ou `null` — c'est-à-dire « à mains nues », ce
     * que les techniques du Moine exigent et ce qui, pour lui, vaut mieux
     * qu'une arme : sa fiche donne « Attaque 1* — when attacking unarmed, roll
     * one additional Attack die », soit les 2 dés que porte `classes_heros`.
     * Nos dés d'attaque venant de l'arme équipée, ne rien porter les rend.
     */
    private function armeEnMain(Personnage $personnage): ?Objet
    {
        // ⚠ LES DEUX mains depuis le dual-wielding : une dague en main gauche
        // suffit à ne plus être à mains nues. Un bouclier, lui, ne compte pas —
        // il ne frappe pas (`Equipement::armesEnMain`).
        return $this->equipement->armesEnMain($personnage)[0]?->objet ?? null;
    }

    /**
     * Les monstres actifs et révélés que touche une frappe balayée : tout ce
     * qui jouxte le héros, diagonales comprises quand la capacité le dit.
     *
     * @return Collection<int, InstanceMonstre>
     */
    private function ciblesBalayees(Quete $quete, EtatPersonnageQuete $etat, bool $diagonales): Collection
    {
        return $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true)
            ->with('monstre')
            ->orderBy('id')
            ->get()
            // VOILE D'OMBRE : le monstre sous le voile ne se balaie pas (« may not
            // be attacked »), comme au menu qui compte les mêmes cibles.
            ->reject(fn (InstanceMonstre $i) => app(MoteurOmbre::class)->contientMonstre($quete, $i))
            // PASSIF INTOUCHABLE : une figure qu'on ne peut pas blesser ne se balaie pas non plus.
            ->reject(fn (InstanceMonstre $i) => $this->dormants->estIntouchable($i))
            // TERROR (Magrian) : ni coup ni balayage pour le héros qui la subit ce tour-ci (même prédicat que le menu).
            ->reject(fn (InstanceMonstre $i) => $this->sorts->terrorisePour($i, $etat->personnage))
            ->filter(fn (InstanceMonstre $i) => $i->position_x !== null
                && $this->heroAuContact($i, (int) $etat->position_x, (int) $etat->position_y, $diagonales));
    }

    /**
     * FURIE (Berserker) — encaisse le prix de la capacité et rend les dés
     * gagnés, ou 0 si l'option n'en demande pas.
     *
     * ⚠ Le montant est PLAFONNÉ par ce que le héros peut payer en restant
     * debout (`pv_body - 1`). La carte dit « up to 2 Body Points » sans se
     * prononcer sur qui s'assomme lui-même ; notre lecture est qu'une capacité
     * dont le texte promet une attaque « immédiate » ne peut pas coucher son
     * porteur avant qu'il ne frappe. C'est une décision de portage, signalée
     * comme telle — le menu, lui, n'offre déjà que les montants payables.
     *
     * @param  array<string, mixed>  $option
     */
    private function payerLaFurie(Personnage $personnage, EtatPersonnageQuete $etat, array $option): int
    {
        $demande = (int) ($option['parametres']['furie'] ?? 0);

        if ($demande <= 0) {
            return 0;
        }

        if (! $this->capacites->disponible($personnage, $etat, 'sacrifice_pv_pour_des')) {
            throw ValidationException::withMessages([
                'option_id' => 'Furie indisponible : capacité absente ou déjà dépensée dans cette quête.',
            ]);
        }

        $noeud = $this->capacites->noeud($personnage, 'sacrifice_pv_pour_des');
        $plafond = min((int) ($noeud->effet['max'] ?? 2), (int) $personnage->pv_body - 1);
        $paye = min($demande, $plafond);

        if ($paye <= 0) {
            throw ValidationException::withMessages([
                'option_id' => 'Furie impossible : il ne reste pas assez de PV de Body à sacrifier.',
            ]);
        }

        // Passe par le point de passage UNIQUE des dégâts au héros : le sang
        // versé est un vrai dégât, il expire les buffs « premier dégât subi »
        // et se voit dans l'état. La source, elle, n'est pas réactive — on
        // n'annule pas d'une réaction un coup qu'on s'est porté soi-même.
        $this->degats->infligerAHeros(
            $personnage, $paye, MoteurDegats::SOURCE_SACRIFICE,
            ['capacite' => $noeud->nom],
        );

        $this->capacites->consommer($personnage, $etat, 'sacrifice_pv_pour_des');

        return $paye;
    }

    /**
     * L'arme est-elle un arc de Vindication encore chargé ? Rend la LIGNE
     * d'inventaire (dont la flèche vient d'être décomptée), ou `null`.
     *
     * La flèche est dépensée ici, avant le jet : elle part que la cible
     * l'arrête ou non — quatre flèches, pas quatre coups au but.
     * ⚠ La destruction de l'arc à la dernière flèche est DIFFÉRÉE : l'appelant
     * journalise le tir, puis brise l'arc (`detruireSiEpuise()`).
     */
    private function flecheDeVindication(?Inventaire $ligne): ?Inventaire
    {
        if ((int) ($ligne?->objet?->effet[MotsClesEquipement::DEGATS_SAUF_BOUCLIER_NOIR] ?? 0) <= 0) {
            return null;
        }

        return $this->charges->consommer($ligne, differerDestruction: true) ? $ligne : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function payloadVindication(
        array $meta,
        InstanceMonstre $instance,
        FaceDeCombat $face,
        int $degats,
        int $pvApres,
        Inventaire $arc,
    ): array {
        $arretee = $face === FaceDeCombat::BouclierNoir;

        return [
            'type' => 'attaque',
            'option_id' => $meta['option_id'] ?? null,
            'libelle' => $meta['libelle'] ?? null,
            'portee' => 'distance',
            'vindication' => true,
            'faces_defense' => [$face->value],
            'faces_attaque' => [],
            // Seul un bouclier noir arrête la flèche : c'est donc la face qui
            // « pare » ce jet, et la seule à entourer en vert.
            'face_defensive' => FaceDeCombat::BouclierNoir->value,
            'des_attaque_effectifs' => 0,
            'touches' => 0,
            'boucliers' => $arretee ? 1 : 0,
            'degats' => $degats,
            'pv_body_apres' => $pvApres,
            'cible_vaincue' => $pvApres <= 0,
            'fleches_restantes' => $this->charges->restantes($arc->fresh()),
            'cible' => ['instance_id' => $instance->id, 'nom' => $instance->nomAffiche()],
        ];
    }

    /**
     * Attaquer les rejetons accrochés — les SIENS ou ceux d'un voisin.
     *
     * « Un héros portant des jetons peut les attaquer, et un héros adjacent à un
     * autre héros portant des jetons peut les attaquer aussi, en ciblant le
     * jeton et non le joueur » (règle de retrait, René 2026-08-10). Soi-même
     * (distance 0) ou au contact (distance 1) — jamais à distance : on arrache
     * une bestiole accrochée, on ne la tire pas d'une salle à l'autre.
     *
     * Combien par attaque ? Le bloc de stats du Rejeton le dit sans qu'on ait à
     * l'inventer : **Body 1, Défense 0**. Un jeton n'a rien pour parer et tombe
     * au premier point — chaque CRÂNE en détache donc un.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDetacherRejetons(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $cibleId = (int) ($parametres['personnage_id'] ?? data_get($option, 'parametres.personnage_id', 0));

        $porteur = $quete->etatsPersonnages()
            ->where('personnage_id', $cibleId)
            ->where('jetons_rejeton', '>', 0)
            ->whereNotNull('position_x')
            ->with('personnage')
            ->first();

        if ($porteur === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucun rejeton à arracher sur ce héros.',
            ]);
        }

        // Soi-même OU un compagnon au contact (orthogonal) : `sontAdjacentes()`
        // ne retient pas la case propre, d'où la comparaison d'identité.
        $surSoi = (int) $porteur->personnage_id === (int) $etat->personnage_id;

        if (! $surSoi && ! Grille::sontAdjacentes(
            (int) $porteur->position_x, (int) $porteur->position_y,
            (int) $etat->position_x, (int) $etat->position_y,
        carte: $quete->carte,
    )) {
            throw ValidationException::withMessages([
                'option_id' => 'Trop loin : on arrache un rejeton sur soi ou sur un compagnon au contact.',
            ]);
        }

        $faces = $this->des->desCombat((int) $etat->personnage?->des_attaque);
        $cranes = count(array_filter($faces, fn ($face) => $face->estCrane()));
        $retires = min($cranes, (int) $porteur->jetons_rejeton);

        $porteur->update(['jetons_rejeton' => (int) $porteur->jetons_rejeton - $retires]);

        $payload = [
            'type' => 'detacher_rejetons',
            'option_id' => $option['id'],
            'cible' => ['personnage_id' => $porteur->personnage_id, 'nom' => $porteur->personnage?->nom],
            'faces_attaque' => array_map(fn ($face) => $face->value, $faces),
            // Un rejeton s'arrache PAR CRÂNE — la figure a Body 1 / Défense 0,
            // elle ne pare rien : il n'y a pas de jet de défense à afficher.
            'face_touchante' => FaceDeCombat::Crane->value,
            'retires' => $retires,
            'restants' => (int) $porteur->fresh()->jetons_rejeton,
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * Les rejetons accrochés rongent leur porteur en fin de tour : 1 PV de Body
     * par jeton, automatique et indéfendable (Jungles of Delthrak, doc 18 §5).
     *
     * Aucun jet, ni d'attaque ni de défense : c'est le seul dégât du jeu qui ne
     * passe par aucun dé. Un héros qui tombe ainsi tombe comme d'un coup reçu.
     */
    /**
     * Le POISON mord en fin de tour : `conditions.effet.degats_pv_body_par_tour`.
     *
     * ⚠ Cette clé est déclarée sur *Empoisonné* depuis la création de la table
     * et n'avait AUCUN lecteur (corrigé le 2026-09-03) : deux pièges — l'Aiguille
     * empoisonnée et la Fiole de poison, tirées aussi par le tombeau et l'établi
     * d'alchimiste — annonçaient au joueur qu'il était empoisonné, et il ne se
     * passait rien. C'était une règle promise et jamais tenue, sur trois
     * producteurs.
     *
     * Même rythme et même endroit que les jetons de Rejeton : c'est le seul
     * saignement que le moteur connaisse, et il est déjà journalisé et affiché.
     *
     * ⚠ On passe par `MoteurDegats::infligerAHeros()` et jamais par une écriture
     * directe : c'est lui qui émet `HerosVaSubirDegats`, applique les réductions
     * de talent, mémorise la source et ouvre les réactions. Un héros qui tombe
     * empoisonné doit se voir offrir son soin d'urgence comme pour toute chute.
     *
     * ⚠ La DURÉE, elle, n'est pas décrémentée ici : `decrementerDurees()` s'en
     * charge en fin de round. Les deux cadences coïncident tant qu'un héros joue
     * une fois par round ; les mêler ferait fondre le poison deux fois trop vite.
     *
     * ⚠ SOURCE DÉDIÉE par condition (Étreinte du Yéti, 2026-09-06) : poison et
     * étreinte saignent tous deux ICI, mais ne doivent jamais se mélanger dans
     * `degats_subis` — la Plume anti-poison rendrait à l'un des PV perdus à
     * l'autre. `degats_pv_body_par_tour_source` porte cette distinction ;
     * l'absence de la clé retombe sur `SOURCE_POISON`, le seul saignement du
     * catalogue avant l'étreinte.
     */
    private function saignerParConditions(EtatPersonnageQuete $etat): void
    {
        $personnage = $etat->personnage;

        if ($personnage === null || $etat->tombe) {
            return;
        }

        foreach ($personnage->conditions()->get() as $condition) {
            $parTour = (int) data_get($condition->effet, 'degats_pv_body_par_tour', 0);

            if ($parTour <= 0) {
                continue;
            }

            $source = (string) data_get(
                $condition->effet, 'degats_pv_body_par_tour_source', MoteurDegats::SOURCE_POISON,
            );

            // Étreinte du Yéti : « …jusqu'à la mort du héros ou celle du Yéti ».
            // Si l'agrippeur est déjà mort (tué pendant que la victime attendait
            // son propre tour), la prise n'a plus de sens — on libère au lieu de
            // saigner un tour de plus. `libererEtreintesOrphelines()` couvre le
            // cas symétrique où c'est un AUTRE héros qui l'achève.
            if ($source === MoteurDegats::SOURCE_ETREINTE) {
                $instanceId = (int) str_replace('etreinte:', '', (string) $condition->pivot->source);
                $vivant = $instanceId > 0 && InstanceMonstre::where('id', $instanceId)
                    ->where('quete_id', $etat->quete_id)->where('etat', 'actif')->exists();

                if (! $vivant) {
                    $personnage->conditions()->detach($condition->id);

                    continue;
                }
            }

            $subis = $this->degats->infligerAHeros(
                $personnage, $parTour, $source,
                ['condition' => $condition->nom],
            );

            $duree = (int) ($condition->pivot->duree ?? 0);
            $this->annoncerSaignement(
                $personnage, $subis, (string) $condition->nom,
                // `duree` = les tics qui restent, celui-ci compris : le dernier vaut 1.
                $duree > 2 ? 'encore '.($duree - 1).' tours' : ($duree === 2 ? 'encore 1 tour' : ($duree === 1 ? 'dernier tour' : null)),
            );

            if ((int) $personnage->fresh()->pv_body === 0) {
                $etat->update(['tombe' => true]); // C4 : à terre, relevable

                // « …jusqu'à la mort du héros » : la chute éteint la prise
                // elle-même, le Yéti redevient libre d'attaquer une autre cible.
                if ($source === MoteurDegats::SOURCE_ETREINTE) {
                    $personnage->conditions()->detach($condition->id);
                }
            }
        }
    }

    private function rongerParRejetons(EtatPersonnageQuete $etat): void
    {
        // Le compte EN BASE, pas celui de la copie tenue par le résolveur : une note de quête pose ses jetons par sa propre
        // copie de l'état (lot E2, les cocons de Delthrak — `Classique\Rejetons`), pendant la résolution même.
        if ($etat->exists) {
            $etat->jetons_rejeton = (int) EtatPersonnageQuete::whereKey($etat->getKey())->value('jetons_rejeton');
            $etat->syncOriginalAttribute('jetons_rejeton');
        }
        $jetons = (int) $etat->jetons_rejeton;
        $personnage = $etat->personnage;

        if ($jetons <= 0 || $personnage === null || $etat->tombe) {
            return;
        }

        $subis = $this->degats->infligerAHeros(
            $personnage, $jetons, MoteurDegats::SOURCE_REJETON, ['jetons' => $jetons],
        );

        $this->annoncerSaignement($personnage, $subis, $jetons > 1 ? "{$jetons} rejetons accrochés" : 'un rejeton accroché');

        if ((int) $personnage->fresh()->pv_body === 0) {
            $etat->update(['tombe' => true]); // C4 : il occupe sa case, relevable
        }
    }

    /**
     * **Double-action du tacticien** — le mouvement d'APRÈS l'attaque.
     *
     * « Peut bouger avant et après son action » (Jungles of Delthrak, p. 48).
     * La carte accorde la permission sans dire quoi en faire : le décrochage est
     * NOTRE lecture, et la seule qui donne un sens à un second mouvement — un
     * monstre qui resterait au contact n'aurait rien gagné à bouger deux fois.
     *
     * Il recule d'un pas hors de portée de tout héros. S'il n'existe aucune case
     * libre non adjacente, il reste où il est : mieux vaut ne pas bouger que
     * reculer dans un autre corps-à-corps.
     *
     * @return array{x: int, y: int}|null
     */
    private function replierTacticien(InstanceMonstre $instance): ?array
    {
        $quete = $instance->quete;

        if ($quete === null) {
            return null;
        }

        $grille = $this->grille($quete, exceptInstanceId: $instance->id);

        $heros = $quete->etatsPersonnages()
            ->where('tombe', false)
            ->whereNotNull('position_x')
            ->get();

        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
            $x = (int) $instance->position_x + $dx;
            $y = (int) $instance->position_y + $dy;

            if (! $grille->estTraversable($x, $y)) {
                continue;
            }

            $auContact = $heros->contains(fn ($h) => Grille::sontAdjacentes(
                (int) $h->position_x, (int) $h->position_y, $x, $y,
                carte: $instance->quete?->carte,
            ));

            if (! $auContact) {
                $instance->update(['position_x' => $x, 'position_y' => $y]);

                return ['x' => $x, 'y' => $y];
            }
        }

        return null;
    }

    /**
     * Dernière case du trajet où la figurine a le DROIT de s'arrêter.
     *
     * Un monstre ordinaire s'arrête au bout de son allonce : sa grille lui
     * interdisait déjà tout le reste. Un traversant (éthéré, agile) a pu se
     * frayer un chemin à travers murs et figures — il peut PASSER, pas
     * stationner. On recule donc jusqu'à la dernière case libre et découverte,
     * et `null` s'il n'en existe aucune (il reste alors sur place).
     *
     * @param  list<array{x: int, y: int}>  $chemin
     * @param  Grille  $reelle  la grille NORMALE (sans franchissement) : ce qui est réellement occupé ou infranchissable
     * @return array{x: int, y: int}|null
     */
    private function derniereCaseOuSArreter(Quete $quete, InstanceMonstre $instance, array $chemin, int $pas, Grille $reelle): ?array
    {
        $traversant = $this->estTraversant($instance);

        // ⚠ Le recul vaut désormais pour TOUT LE MONDE, et plus seulement pour
        // les traversants : depuis que les monstres se franchissent entre eux
        // (2026-09-04), une créature ordinaire peut elle aussi terminer son
        // chemin sur la case d'une autre. Rendre `$chemin[$pas - 1]` sans le
        // vérifier empilait deux figurines.
        //
        // ⚠ Grille reçue, jamais reconstruite ici : la publication des destinations (`destinationsMonstreArene()`)
        // la rejoue pour CHAQUE case candidate — une `FabriqueGrille::pour()` par candidat, c'est une requête par case.
        $decouvertes = $quete->sallesDecouvertes();

        for ($i = $pas - 1; $i >= 0; $i--) {
            $case = $chemin[$i];

            // ⚠ La salle DÉCOUVERTE ne concerne que les traversants : un monstre
            // ordinaire vit dans les salles que le groupe n'a pas ouvertes, et
            // l'y interdire le clouerait sur place. Ce qui vaut pour tous, c'est
            // de ne pas s'arrêter sur une figure.
            // Mare, Brasier : « may not end their turn occupying the same space »
            // — « creatures », monstres compris (`Grille::arretInterditParTerrain()`).
            if ($reelle->estTraversable((int) $case['x'], (int) $case['y'])
                && ! $reelle->arretInterditParTerrain((int) $case['x'], (int) $case['y'])
                && (! $traversant || $this->salleDecouverte($quete, $decouvertes, (int) $case['x'], (int) $case['y']))) {
                return $case;
            }
        }

        return null;
    }

    /**
     * `derniereCaseOuSArreter()` pour une figure de PLUSIEURS cases : toute l'emprise ancrée sur `$case` est-elle une
     * place où s'arrêter ? Sur la grille RÉELLE (`$reelle`, sans franchissement) : aucune case occupée par une figure,
     * aucune roche, aucun terrain qui interdit l'arrêt (`empriseArretPossible()`) ; et, pour un traversant (éthéré,
     * agile), aucune case dans une salle non découverte — la garde de `derniereCaseOuSArreter()`, case par case.
     *
     * @param  array{x: int, y: int}  $case
     * @param  array{l: int, h: int}  $emprise
     */
    private function empriseOuSArreter(Quete $quete, Grille $reelle, InstanceMonstre $instance, array $case, array $emprise): bool
    {
        if (! $reelle->empriseArretPossible((int) $case['x'], (int) $case['y'], $emprise['l'], $emprise['h'])) {
            return false;
        }

        if (! $this->estTraversant($instance)) {
            return true;
        }

        $decouvertes = $quete->sallesDecouvertes();

        foreach ($reelle->cellulesEmprise((int) $case['x'], (int) $case['y'], $emprise['l'], $emprise['h']) as $c) {
            if (! $this->salleDecouverte($quete, $decouvertes, (int) $c['x'], (int) $c['y'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * La case appartient-elle à une salle DÉCOUVERTE (ou à un couloir) ?
     *
     * « Jamais dans une zone non découverte » : un éthéré ne doit pas traverser
     * un mur pour aller se poster dans une pièce que le groupe n'a pas encore
     * ouverte — il y serait invisible et injouable.
     *
     * @param  list<int>  $decouvertes
     */
    private function salleDecouverte(Quete $quete, array $decouvertes, int $x, int $y): bool
    {
        // Le point de passage unique : `Salles::decouverte()` (couloir compris, jamais « non découvert »).
        return Salles::decouverte((array) data_get($quete->carte?->grille, 'salles', []), $decouvertes, $x, $y);
    }

    /**
     * Coupe le chemin à la PREMIÈRE case adjacente à une créature à racines
     * entravantes — « un héros entrant dans une case adjacente au monstre voit
     * son mouvement stoppé net » (Jungles of Delthrak, p. 49).
     *
     * Le héros s'arrête SUR cette case : il est entré, la racine l'a saisi. Un
     * arrêt une case avant l'aurait empêché d'atteindre la créature au contact,
     * donc de la frapper — l'inverse de ce que la carte décrit.
     *
     * @param  list<array{x: int, y: int}>  $chemin
     * @return list<array{x: int, y: int}>
     */
    private function tronquerSurRacines(Quete $quete, array $chemin, ?Personnage $personnage = null): array
    {
        $gardiens = $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true)
            ->with('monstre')
            ->get()
            ->filter(fn (InstanceMonstre $i) => in_array('racines_entravantes', (array) ($i->monstre?->capacites ?? []), true));

        if ($gardiens->isEmpty()) {
            return $chemin;
        }

        foreach ($chemin as $index => $case) {
            $adjacent = $gardiens->contains(fn (InstanceMonstre $i) => Grille::sontAdjacentes(
                (int) $i->position_x, (int) $i->position_y, (int) $case['x'], (int) $case['y'],
            carte: $quete->carte,
        ));

            if (! $adjacent) {
                continue;
            }

            // `ignore_terrain_entravant` (Ronces complices, druide) : le
            // porteur n'est jamais arrêté ICI — mais l'annonce ne part QUE
            // si la troncature aurait vraiment eu lieu (une case avant la
            // fin du chemin) : un talent qui ne joue pas n'émet pas de popup.
            if ($personnage !== null && $this->talents->a($personnage, 'ignore_terrain_entravant')) {
                if ($index < count($chemin) - 1) {
                    $noeud = $this->talents->noeud($personnage, 'ignore_terrain_entravant');

                    if ($noeud !== null) {
                        $this->annonces->annoncer($personnage, $noeud, 'ignore les racines entravantes');
                    }
                }

                return $chemin;
            }

            return array_slice($chemin, 0, $index + 1);
        }

        return $chemin;
    }

    /**
     * CHAUSSE-TRAPPES — « If a creature moves onto a caltrops tile, they roll
     * one combat die. If it lands on a white shield, they may continue their
     * movement. On any other roll result, their movement ends. »
     *
     * Vaut pour les héros ET les monstres : c'est bien la formule de la carte
     * (« a creature »), et c'est même contre les monstres que l'objet se pose.
     *
     * ⚠ Comme pour les racines, l'appelant doit REÉCRIRE `$x`/`$y` sur la
     * dernière case rendue : plus bas, l'arrivée retombe sur la destination
     * DEMANDÉE quand rien ne l'arrête, et le héros se téléporterait à bon port
     * en ayant l'air stoppé.
     *
     * ⚠ La case de DÉPART ne déclenche rien : on n'y « entre » pas, on y est
     * déjà — sinon un héros qui pose sa tuile puis reprend son mouvement se
     * piégerait lui-même.
     *
     * LOT E4 (mode classique, *Rise of the Dread Moon* p. 3) — une chausse-trappe CACHÉE (`cachee: true`, posée par
     * `CarteConstruite` pour `chausse-trappes-cachees`) ne s'arrête QUE les héros : « a monster never triggers a hidden caltrops
     * tile ». Son jet et son arrêt sont ceux de la tuile posée — ce point de passage reste le seul. `$annoncer` (la marche réelle,
     * jamais un aperçu) publie chaque jet sur le fil (`piege_declenche`, `contexte: pas`), et seulement pour une quête construite.
     *
     * @param  list<array{x: int, y: int}>  $chemin
     * @return list<array{x: int, y: int}>
     */
    private function tronquerSurChausseTrappes(Quete $quete, array $chemin, ?Personnage $personnage = null, ?InstanceMonstre $monstre = null, bool $annoncer = false): array
    {
        $tuiles = $this->chausseTrappes($quete);

        // ⚠ Le trajet d'un MONSTRE commence par sa case de départ (repiquée en tête) : elle n'est jamais « entrée ». Celui d'un
        // HÉROS ne la contient pas : sa case 0 est la première case franchie, et doit être testée — un pas d'une seule case
        // compris. Corrigé en classique au lot E4, puis en RPG et en arène sur décision de René (2026-11-29) : l'ancienne garde
        // « index 0 » laissait passer un héros dont le PREMIER pas tombait sur une chausse-trappe.
        $premiere = $monstre !== null ? 1 : 0;

        if ($tuiles === [] || count($chemin) <= $premiere) {
            return $chemin;
        }

        $ignoreTerrain = $personnage !== null && $this->talents->a($personnage, 'ignore_terrain_entravant');

        foreach ($chemin as $index => $case) {
            if ($index < $premiere) {
                continue;
            }

            $piegee = array_filter($tuiles, fn (array $t) => (int) $t['x'] === (int) $case['x']
                && (int) $t['y'] === (int) $case['y']);

            // Lot E4 : une chausse-trappe CACHÉE ne s'arrête jamais une figure (« a monster never triggers a hidden caltrops tile »).
            if ($monstre !== null) {
                $piegee = array_filter($piegee, fn (array $t) => ! ($t['cachee'] ?? false));
            }

            if ($piegee === []) {
                continue;
            }

            // `ignore_terrain_entravant` (Ronces complices, druide) : le
            // porteur ne lance JAMAIS le dé de la tuile — pas seulement « il
            // le réussit toujours ». On annonce donc le risque évité, sans en
            // rejouer l'issue (rejouer un dé qu'on n'a pas lancé déciderait
            // du hasard d'un autre héros).
            if ($ignoreTerrain) {
                $noeud = $this->talents->noeud($personnage, 'ignore_terrain_entravant');

                if ($noeud !== null) {
                    $this->annonces->annoncer($personnage, $noeud, 'franchit une chausse-trappe sans y risquer de jet');
                }

                continue;
            }

            $face = $this->des->deCombat();
            $arrete = $face !== FaceDeCombat::BouclierBlanc;
            $cachee = (bool) (collect($piegee)->first()['cachee'] ?? false);

            if ($annoncer && $quete->estConstruite()) {
                $acteur = $monstre !== null
                    ? ['type' => 'monstre', 'id' => $monstre->id, 'nom' => $monstre->nomAffiche()]
                    : ['type' => 'personnage', 'id' => $personnage?->id, 'nom' => $personnage?->nom];

                app(TamponAnnonces::class)->annoncer($quete->groupe, [
                    'type' => 'piege_declenche',
                    'contexte' => 'pas',
                    'piege' => ['nom' => $cachee ? 'Chausse-trappes cachées' : 'Chausse-trappes'],
                    'personnage' => $personnage === null ? null : ['id' => $personnage->id, 'nom' => $personnage->nom],
                    'monstre' => $monstre?->nomAffiche(),
                    'case' => ['x' => (int) $case['x'], 'y' => (int) $case['y']],
                    'faces' => [$face->value],
                    'arret' => $arrete,
                    'degats' => 0,
                    'fin_de_tour' => false,
                ], $acteur);
            }

            if (! $arrete) {
                continue;
            }

            return array_slice($chemin, 0, $index + 1);
        }

        return $chemin;
    }

    /**
     * TERRAIN de cette carte (`carte.grille['terrain']`), enrichi du `nom` et
     * de l'`effet` de catalogue — même jointure que `FabriqueGrille::pour()`,
     * mais celle-ci lit les RÈGLES (`effet`) là où `FabriqueGrille` ne lit que
     * les deux drapeaux de blocage et le coût. Boucle SÉPARÉE, volontairement :
     * relire `FabriqueGrille` depuis ici l'obligerait à publier `effet`, une
     * donnée dont ni le déplacement ni la ligne de vue n'ont besoin.
     *
     * @return list<array{x: int, y: int, terrain_id: int, nom: string, effet: array<string, mixed>, paire_id: ?string}>
     */
    private function terrainDeLaCarte(Quete $quete): array
    {
        $entrees = (array) data_get($quete->carte?->grille, 'terrain', []);

        if ($entrees === []) {
            return [];
        }

        $catalogue = Terrain::query()
            ->whereIn('id', array_values(array_unique(array_column($entrees, 'terrain_id'))))
            ->get(['id', 'nom', 'effet'])
            ->keyBy('id');

        $resultat = [];

        foreach ($entrees as $entree) {
            $type = $catalogue->get($entree['terrain_id'] ?? null);

            if ($type === null) {
                continue;
            }

            $resultat[] = [
                'x' => (int) $entree['x'],
                'y' => (int) $entree['y'],
                'terrain_id' => (int) $type->id,
                'nom' => (string) $type->nom,
                'effet' => (array) $type->effet,
                'paire_id' => $entree['paire_id'] ?? null,
                // GLISSIÈRE (mode classique, lot E2) : la case d'arrivée écrite par l'auteur, ou `null`.
                'sortie' => is_array($entree['sortie'] ?? null) ? ['x' => (int) $entree['sortie']['x'], 'y' => (int) $entree['sortie']['y']] : null,
                // Plaque (bloc ou motif, 2026-10-24) : le groupe commun aux cases d'une même pose — un Brasier ne se paie
                // qu'UNE fois par déplacement (`saignerSurRiviere()`). `null` pour une case isolée.
                'groupe_id' => isset($entree['groupe_id']) ? (string) $entree['groupe_id'] : null,
            ];
        }

        return $resultat;
    }

    /**
     * Ce chemin traverse-t-il au moins une case de TERRAIN GÊNANT (`entravant`) ?
     *
     * @param  list<array{x: int, y: int}>  $chemin
     */
    private function traverseTerrainEntravant(Quete $quete, array $chemin): bool
    {
        foreach ($chemin as $case) {
            if (! empty($this->terrainSur($quete, (int) $case['x'], (int) $case['y'])['effet']['entravant'])) {
                return true;
            }
        }

        return false;
    }

    /** Entrée de terrain posée exactement sur (x, y), ou `null`. */
    private function terrainSur(Quete $quete, int $x, int $y): ?array
    {
        foreach ($this->terrainDeLaCarte($quete) as $entree) {
            if ($entree['x'] === $x && $entree['y'] === $y) {
                return $entree;
            }
        }

        return null;
    }

    /**
     * GLACE GLISSANTE / GLISSIÈRE DE GLACE (doc 18 §4) — même famille que
     * `tronquerSurChausseTrappes()` juste au-dessus : contact avec la tuile,
     * jet immédiat, chemin tronqué à cette case si l'effet déclenche.
     *
     * ⚠ POLARITÉ INVERSE de la chausse-trappe : là où bouclier blanc = SAUF
     * (« may continue »), ici bouclier blanc = DANGER (« bouclier blanc =
     * chute et fin de tour », doc 18 §4). Toute autre face = passage normal,
     * sans effet — le vocabulaire ne déclare QUE `sur.bouclier_blanc`.
     *
     * Glissière de glace porte `fin_tour` au SOMMET d'`effet`, INCONDITIONNEL
     * (hors de `sur`) : « une glissière fait toujours sortir du tour, la carte
     * ne roule le dé que pour la BLESSURE » — le tour finit qu'on touche
     * bouclier blanc ou non, seul `degats_pv_body` dépend du jet.
     *
     * ⚠ La Chambre forte de glace (`recurrent`) est explicitement ÉCARTÉE ici
     * — son jet n'est pas un jet d'ENTRÉE, c'est `saignerParTerrain()`, en fin
     * de tour, qui la lit. La Rivière gelée l'est tout autant, mais pour une
     * raison distincte : son jet EST un jet de contact, mais aucune de ses
     * faces ne nomme `chute`/`fin_tour` — `$peutArreter` ci-dessous l'écarte
     * AVANT de lancer le moindre dé, pour ne pas en rouler un ici qui ne
     * servirait jamais (`saignerSurRiviere()`, plus bas, est la SEULE à la
     * lire — un jet par case, jamais deux).
     *
     * Renseigne `$this->evenementGlace` (réinitialisé dans `resoudre()`)
     * plutôt que de retourner autre chose qu'un chemin : `resoudreDeplacement()`
     * lit ce canal pour infliger les dégâts, publier l'annonce et forcer le
     * créneau `tour` — même patron que `$mouvementsAnime` pour l'animation.
     *
     * ⚠ Comme pour les racines et les chausse-trappes, l'appelant doit
     * REÉCRIRE `$x`/`$y` sur la dernière case rendue (le piège le plus cher de
     * ce chantier) : sinon le héros arrive à bon port en ayant l'air stoppé.
     *
     * ⚠ PAS de garde « index 0 = case de départ » ici, contrairement à
     * `tronquerSurChausseTrappes()` : celle-ci ne peut se le permettre QUE
     * parce que le déplacement des MONSTRES lui repique leur position en tête
     * de `$chemin` avant l'appel (voir ce site). Le déplacement des HÉROS,
     * lui, passe `$chemin` tel que rendu par `Grille::chemin()` — qui EXCLUT
     * déjà la case de départ (elle boucle « tant que la clé n'est pas le
     * départ », sans jamais l'ajouter). `$chemin[0]` y est donc déjà la
     * PREMIÈRE case réellement entrée, jamais le départ : un héros qui glisse
     * dès son premier pas doit être arrêté dès ce premier pas — « posée au
     * CONTACT », dit la carte (doc 18 §4).
     *
     * @param  list<array{x: int, y: int}>  $chemin
     * @return list<array{x: int, y: int}>
     */
    private function tronquerSurGlace(Quete $quete, array $chemin, ?Personnage $personnage = null): array
    {
        if ($chemin === []) {
            return $chemin;
        }

        $ignoreTerrain = $personnage !== null && $this->talents->a($personnage, 'ignore_terrain_entravant');

        foreach ($chemin as $index => $case) {
            $entree = $this->terrainSur($quete, (int) $case['x'], (int) $case['y']);

            if ($entree === null || ($entree['effet']['recurrent'] ?? null) !== null) {
                continue; // Chambre forte de glace : hors périmètre, saignerParTerrain() s'en charge
            }

            // RAQUETTES DE VITESSE — « annule la glace glissante » : NOMME la
            // tuile « Glace glissante », pas la Glissière (tuile distincte,
            // non citée par la carte). Aucun dé n'est même lancé : un porteur
            // équipé ne risque rien à cette case, exactement comme un talent
            // `ignore_terrain_entravant` plus haut.
            if ($entree['nom'] === 'Glace glissante'
                && $personnage !== null && $this->equipement->annuleGlaceGlissante($personnage)) {
                continue;
            }

            $effet = $entree['effet'];
            $nbDes = (int) ($effet['jet_des_combat'] ?? 0);
            $finTourInconditionnel = (bool) ($effet['fin_tour'] ?? false);

            // ⚠ Cette tuile peut-elle un jour ARRÊTER (chute/fin_tour), sur
            // N'IMPORTE quelle face ? Vérifié sur le VOCABULAIRE déclaré, pas
            // sur le jet — AVANT de lancer le moindre dé. La Rivière gelée
            // porte `jet_des_combat` mais AUCUNE face n'y nomme `chute` ni
            // `fin_tour` (seul `degats_pv_body`, lu par `saignerSurRiviere()`
            // sur le chemin RÉELLEMENT foulé) : sans cette garde, chaque case
            // de rivière traversée aurait roulé un dé ICI pour ne jamais s'en
            // servir, PUIS un second dans `saignerSurRiviere()` — deux jets
            // pour un seul événement, et le second décalé par le premier dans
            // toute séquence de dés non uniforme.
            $peutArreter = $finTourInconditionnel;
            if (! $peutArreter) {
                foreach ((array) ($effet['sur'] ?? []) as $issuePossible) {
                    if (is_array($issuePossible)
                        && (array_key_exists('chute', $issuePossible) || array_key_exists('fin_tour', $issuePossible))) {
                        $peutArreter = true;

                        break;
                    }
                }
            }

            if (($nbDes < 1 && ! $finTourInconditionnel) || ! $peutArreter) {
                continue; // ne peut jamais arrêter le tour : pas la couture de cette méthode
            }

            // `ignore_terrain_entravant` (Ronces complices, druide) : le
            // porteur ne lance JAMAIS le(s) dé(s) de cette tuile — rejouer
            // l'issue qu'il évite déciderait du hasard d'un autre héros. On
            // annonce le risque évité, sans le dé.
            if ($ignoreTerrain) {
                $noeud = $this->talents->noeud($personnage, 'ignore_terrain_entravant');

                if ($noeud !== null) {
                    $this->annonces->annoncer($personnage, $noeud, "franchit {$entree['nom']} sans y risquer de jet");
                }

                continue;
            }

            $issue = [];
            for ($i = 0; $i < $nbDes; $i++) {
                $nomFace = match ($this->des->deCombat()) {
                    FaceDeCombat::BouclierBlanc => 'bouclier_blanc',
                    FaceDeCombat::BouclierNoir => 'bouclier_noir',
                    default => 'crane',
                };
                $issue = [...$issue, ...(array) ($effet['sur'][$nomFace] ?? [])];
            }

            // Sans fin de tour inconditionnelle (Glissière), seule une issue qui
            // NOMME `chute` ou `fin_tour` déclenche quoi que ce soit — un jet
            // qui tombe sur une AUTRE face que celle(s) qui arrêtent (ex. Glace
            // glissante sur crâne) est un passage normal. `$peutArreter`
            // ci-dessus a déjà écarté les tuiles qui ne PEUVENT jamais nommer
            // ces clés (Rivière gelée) — cette garde-ci ne reste nécessaire que
            // pour le jet RÉELLEMENT tombé sur une face sans effet.
            if (! $finTourInconditionnel
                && ! array_key_exists('chute', $issue) && ! array_key_exists('fin_tour', $issue)) {
                continue;
            }

            $this->evenementGlace = [
                'terrain' => $entree['nom'],
                'x' => (int) $case['x'],
                'y' => (int) $case['y'],
                'chute' => (bool) ($issue['chute'] ?? false),
                'fin_tour' => $finTourInconditionnel || (bool) ($issue['fin_tour'] ?? false),
                'degats_pv_body' => (int) ($issue['degats_pv_body'] ?? 0),
            ];

            return array_slice($chemin, 0, $index + 1);
        }

        return $chemin;
    }

    /**
     * CHAMBRE FORTE DE GLACE (doc 18 §4, `recurrent: par_tour_dans_la_zone`) —
     * « inflige 1 Body Point par tour passé dedans, sur un skull ». Appelée au
     * MÊME RYTHME que `saignerParConditions()` juste à côté (fin de tour
     * explicite, créneau `tour`) : le héros saigne sur la case où il TERMINE
     * son tour, jamais sur celle où il l'a commencé — traverser la chambre
     * sans s'y arrêter n'y laisse rien.
     *
     * ⚠ Ce n'est PAS un cas de `saignerParConditions()` : cette dernière
     * n'interroge que `$personnage->conditions()` (poison, étreinte), toutes
     * PORTÉES par le héros. Ici la source est le TERRAIN lui-même — d'où une
     * méthode SŒUR plutôt qu'une branche de plus dans celle du poison.
     *
     * Passe par `MoteurDegats::infligerAHeros()` avec `self::SOURCE_DEGATS_TERRAIN`,
     * hors de `ReactionEffet::SOURCES_REACTIVES` — un danger de DÉCOR, pas un
     * coup reçu, même raison que le poison et l'étreinte du Yéti.
     */
    private function saignerParTerrain(EtatPersonnageQuete $etat): void
    {
        $personnage = $etat->personnage;

        if ($personnage === null || $etat->tombe || $etat->position_x === null || $etat->quete === null) {
            return;
        }

        $entree = $this->terrainSur($etat->quete, (int) $etat->position_x, (int) $etat->position_y);

        if ($entree === null || ($entree['effet']['recurrent'] ?? null) !== 'par_tour_dans_la_zone') {
            return;
        }

        $effet = $entree['effet'];

        // ANNEAU DE CHALEUR — le dégât de terrain porte désormais une NATURE
        // (`effet.type_degat`, Chambre forte de glace = froid) : un porteur
        // immunisé au froid ne saigne pas ici, exactement comme il ne
        // brûlerait pas d'un sort de feu. Vérifié AVANT tout jet, comme
        // `tronquerSurGlace()` le fait pour les Raquettes de Vitesse — un
        // porteur protégé ne roule même pas le dé de la chambre.
        if ($this->sorts->absorbeDegat($personnage, $effet['type_degat'] ?? null)) {
            return;
        }

        $nbDes = (int) ($effet['jet_des_combat'] ?? 0);

        if ($nbDes < 1) {
            return;
        }

        $montant = 0;
        for ($i = 0; $i < $nbDes; $i++) {
            $nomFace = match ($this->des->deCombat()) {
                FaceDeCombat::BouclierBlanc => 'bouclier_blanc',
                FaceDeCombat::BouclierNoir => 'bouclier_noir',
                default => 'crane',
            };
            $montant += (int) ($effet['sur'][$nomFace]['degats_pv_body'] ?? 0);
        }

        if ($montant < 1) {
            return;
        }

        $retenus = $this->degats->infligerAHeros(
            $personnage, $montant, self::SOURCE_DEGATS_TERRAIN, ['terrain' => $entree['nom']],
        );

        $this->annoncerSaignement($personnage, $retenus, (string) $entree['nom']);

        if ($retenus > 0 && (int) $personnage->fresh()->pv_body === 0) {
            $etat->update(['tombe' => true]); // C4, symétrique de saignerParConditions()/rongerParRejetons()
        }
    }

    /**
     * LE point de passage des dégâts qui mordent SANS qu'aucune action ne les
     * retourne, en fin de tour : poison, étreinte, rejetons, terrain (Chambre forte).
     * Jusqu'au verdict Jungle (2026-10-10 §1) ils n'étaient que dans les PV : le
     * joueur voyait sa jauge baisser sans qu'une ligne dise pourquoi.
     *
     * ⚠ Dit ce que le moteur a RETENU (`$subis`, après réductions et réactions), pas
     * ce qu'il avait prévu : un poison réduit à zéro par un talent se dit aussi.
     *
     * @param  string|null  $reste  ce qu'il reste à subir (« encore 2 tours »), si le moteur le sait
     */
    private function annoncerSaignement(Personnage $personnage, int $subis, string $cause, ?string $reste = null): void
    {
        $groupe = $personnage->groupeActif;

        if ($groupe === null) {
            return;
        }

        $pv = (int) $personnage->fresh()->pv_body;
        $max = (int) $personnage->pv_body_max;

        $texte = $subis > 0
            ? "{$personnage->nom} : {$cause} — −{$subis} PV ({$pv}/{$max}".($reste !== null ? ", {$reste}" : '').')'
                .($pv === 0 ? ' — il tombe' : '')
            : "{$personnage->nom} : {$cause} — aucun dégât".($reste !== null ? " ({$reste})" : '');

        app(TamponAnnonces::class)->annoncer($groupe, [
            'type' => 'saignement',
            'personnage_id' => (int) $personnage->id,
            'personnage' => $personnage->nom,
            'cause' => $cause,
            'degats' => $subis,
            'pv_body_apres' => $pv,
            'tombe' => $pv === 0,
            'reste' => $reste,
            'texte' => $texte,
        ], ['type' => 'personnage', 'id' => (int) $personnage->id, 'nom' => $personnage->nom]);
    }

    /**
     * RIVIÈRE GELÉE (Icy River, doc 18 §4) — « coûte 2 cases de déplacement
     * par case, dégâts sur bouclier blanc ». Troisième famille de dégâts de
     * terrain, distincte à DESSEIN des deux précédentes :
     *  - `tronquerSurGlace()` gère les dégâts qui ARRÊTENT le tour (Glace
     *    glissante/Glissière) — un jet AVANT le déplacement effectif, ancré à
     *    UNE case, invalidé en bloc si un piège postérieur raccourcit le
     *    trajet avant d'y arriver.
     *  - `saignerParTerrain()` gère les dégâts RÉCURRENTS (Chambre forte) —
     *    à la FIN du tour, sur la case où le héros s'arrête.
     *  - Ici : des dégâts SANS arrêt, une case n'empêchant jamais d'entrer
     *    dans la suivante. Mélanger cette famille à `tronquerSurGlace()`
     *    aurait réintroduit son ancrage à une case unique — invalidant TOUT
     *    le trajet si un piège postérieur raccourcit le chemin, alors qu'ici
     *    chaque case déjà entrée doit rester acquise pour elle-même.
     *
     * Balayée sur le chemin RÉELLEMENT foulé (`$cheminParcouru`, après
     * pièges/racines/tunnel) — jamais sur le chemin brut — pour ne jamais
     * faire saigner une case que le héros n'a en fait pas atteinte.
     *
     * ⚠ Exclut explicitement les tuiles récurrentes (`recurrent`, déjà lues
     * par `saignerParTerrain()`) et celles qui portent `chute`/`fin_tour`
     * sur AU MOINS une face (déjà lues par `tronquerSurGlace()`) — sans quoi
     * Glace glissante et Glissière saigneraient DEUX FOIS pour le même pas.
     *
     * ⚠ ANNEAU DE CHALEUR (2026-09-10) : `absorbeDegat()` est consulté PAR
     * CASE, avant même de lancer son dé — une case dont la nature est couverte
     * ne coûte ni jet ni charge. Vérifié À CHAQUE case plutôt qu'une fois pour
     * le trajet entier : rien n'empêche qu'un futur terrain porte une AUTRE
     * nature sur le même chemin, et l'immunité ne doit couvrir que la sienne.
     *
     * ⚠ JUNGLES OF DELTHRAK (2026-10-09) : le BRASIER (« Any CREATURE who moves
     * through the bonfire must roll 1 combat die. If they roll a skull, they
     * suffer 1 Body Point », p. 4) emprunte CE MÊME lecteur — un jet par case
     * entrée, jamais d'arrêt — avec une autre face (un crâne) et une nature de
     * feu. Deux différences, toutes deux portées par la DONNÉE et non par un
     * second lecteur : `sur.crane` au lieu de `sur.bouclier_blanc`, et le
     * MONSTRE y est soumis (`$pourMonstre`), alors que la rivière gelée
     * l'épargne (`ignore_par_monstres`, lu ici). Le retour détaille CHAQUE jet —
     * un dé lancé sans effet est aussi une information que la table doit voir
     * (« effet automatique que rien n'annonce »).
     *
     * ⚠ PAR PLAQUE, pas par case (2026-10-24) : « Any creature who moves through
     * the bonfire » vise LE brasier, et le socle de deux cases de côté n'en est
     * qu'un. Un groupe (`groupe_id`) n'est lancé qu'UNE fois par trajet : le
     * premier jet est celui de la case d'entrée, et `terrain_jets` le publie à
     * cette case. Une case SANS groupe (terrain d'avant les plaques) lance comme
     * avant — un test épingle les deux comportements.
     *
     * @param  list<array{x: int, y: int}>  $cheminParcouru
     * @return array{degats: int, jets: list<array{terrain: string, x: int, y: int, face: string, degats: int}>}
     */
    private function saignerSurRiviere(Quete $quete, array $cheminParcouru, ?Personnage $personnage = null, bool $pourMonstre = false): array
    {
        $total = 0;
        $jets = [];
        // UN JET PAR PLAQUE TRAVERSÉE (2026-10-24, Jungles of Delthrak) : un bloc ou un motif de Brasier se franchit en UN
        // seul jet pendant le déplacement, pas une fois par case du bloc. Les groupes déjà joués sont retenus ICI, pour CE
        // trajet seulement — un déplacement suivant rejoue le brasier. Une case sans `groupe_id` (terrain d'avant les plaques,
        // Rivière gelée) compte toujours pour elle-même : son comportement ne change pas.
        $groupesJoues = [];

        foreach ($cheminParcouru as $case) {
            $entree = $this->terrainSur($quete, (int) $case['x'], (int) $case['y']);

            if ($entree === null) {
                continue;
            }

            $effet = $entree['effet'];

            if (($effet['recurrent'] ?? null) !== null || ($effet['fin_tour'] ?? false)) {
                continue; // Chambre forte / Glissière : déjà couvertes ailleurs
            }

            if (($entree['groupe_id'] ?? null) !== null) {
                if (isset($groupesJoues[$entree['groupe_id']])) {
                    continue; // ce brasier a déjà été traversé pendant CE déplacement : un seul jet
                }

                $groupesJoues[$entree['groupe_id']] = true;
            }

            // « Monsters suffer neither movement penalties nor damage from the
            // icy river » : la tuile le dit, le monstre ne saigne pas.
            if ($pourMonstre && ! empty($effet['ignore_par_monstres'])) {
                continue;
            }

            $sur = (array) ($effet['sur'] ?? []);
            $bloque = false;

            foreach ($sur as $issue) {
                if (is_array($issue) && (array_key_exists('chute', $issue) || array_key_exists('fin_tour', $issue))) {
                    $bloque = true;

                    break;
                }
            }

            if ($bloque) {
                continue; // Glace glissante : déjà couverte par tronquerSurGlace()
            }

            if ($personnage !== null && $this->sorts->absorbeDegat($personnage, $effet['type_degat'] ?? null)) {
                continue; // Anneau de Chaleur : cette case-là ne blesse pas
            }

            $nbDes = (int) ($effet['jet_des_combat'] ?? 0);

            for ($i = 0; $i < $nbDes; $i++) {
                $nomFace = match ($this->des->deCombat()) {
                    FaceDeCombat::BouclierBlanc => 'bouclier_blanc',
                    FaceDeCombat::BouclierNoir => 'bouclier_noir',
                    default => 'crane',
                };
                $degats = (int) ($sur[$nomFace]['degats_pv_body'] ?? 0);
                $total += $degats;
                $jets[] = [
                    'terrain' => (string) $entree['nom'], 'x' => (int) $entree['x'], 'y' => (int) $entree['y'],
                    'face' => $nomFace, 'degats' => $degats,
                ];
            }
        }

        return ['degats' => $total, 'jets' => $jets];
    }

    /**
     * BRASIER, côté MONSTRE (« Any creature who moves through the bonfire… »,
     * Jungles of Delthrak p. 4) : le chemin qu'un monstre vient de parcourir est
     * balayé par le MÊME lecteur que celui du héros (`saignerSurRiviere()`), puis
     * les dégâts passent par `MoteurDegats::infligerAMonstre()` — le point de
     * passage de tout PV de monstre qui tombe (phases, survie, rédemption).
     *
     * ⚠ Un monstre brûlé peut mourir EN MARCHANT : l'appelant relit son état
     * avant d'attaquer. Rend `null` quand rien n'a été lancé — le fil reste
     * muet pour un trajet sans terrain.
     *
     * @param  list<array{x: int, y: int}>  $chemin
     * @return array{type: string, monstre: string, id: int, degats: int, jets: list<array<string, mixed>>, pv_body: int, vaincu: bool}|null
     */
    private function blesserMonstreSurLeChemin(Groupe $groupe, Quete $quete, InstanceMonstre $instance, array $chemin, array $acteur): ?array
    {
        if ($chemin === []) {
            return null;
        }

        ['degats' => $degats, 'jets' => $jets] = $this->saignerSurRiviere($quete, $chemin, null, pourMonstre: true);

        if ($jets === []) {
            return null;
        }

        $resultat = ['pv_body' => (int) $instance->pv_body, 'vaincu' => false];

        if ($degats > 0) {
            $resultat = $this->degats->infligerAMonstre($instance, $degats, self::SOURCE_DEGATS_TERRAIN, ['terrain' => $jets[0]['terrain']]);
        }

        $payload = [
            'type' => 'terrain_monstre',
            'monstre' => $instance->nomAffiche(),
            'id' => (int) $instance->id,
            'degats' => $degats,
            'jets' => $jets,
            'pv_body' => (int) $resultat['pv_body'],
            'vaincu' => (bool) $resultat['vaincu'],
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * TUNNEL DE GLACE (Ice Tunnels, doc 18 §4) — paires de téléportation
     * posées par `AssembleurCarte::placerTerrains()` (`terrain_id` partagé,
     * `paire_id` commun aux DEUX extrémités). Résolu sur la case d'ARRIVÉE
     * déjà déterminée par l'appelant — jamais avant le contrôle des pièges,
     * sans quoi un héros arrêté net avant l'entrée « traverserait » quand même.
     *
     * ⚠ TRAVERSER N'EST PAS S'ARRÊTER, mais ici c'est la SORTIE qui doit être
     * libre : si l'autre extrémité est occupée par une figure, la
     * téléportation est refusée et le héros reste sur l'entrée — deux
     * figurines ne partagent jamais une case.
     *
     * ⚠ JAMAIS dans une salle NON DÉCOUVERTE — même garde que
     * `derniereCaseOuSArreter()` pour un traversant (éthéré/agile) : un héros
     * qui apparaîtrait dans une pièce que le groupe n'a pas ouverte y serait
     * invisible et injouable.
     *
     * @return array{x: int, y: int}|null la nouvelle position si téléporté, `null` si rien n'a bougé
     */
    private function teleporterSiTunnel(Quete $quete, Personnage $personnage, int $x, int $y): ?array
    {
        $entree = $this->terrainSur($quete, $x, $y);

        if ($entree === null || ! in_array($entree['effet']['teleportation'] ?? false, [true, 'contact'], true) || $entree['paire_id'] === null) {
            return null;
        }

        $autre = null;
        foreach ($this->terrainDeLaCarte($quete) as $candidate) {
            if ($candidate['paire_id'] === $entree['paire_id']
                && ($candidate['x'] !== $x || $candidate['y'] !== $y)) {
                $autre = $candidate;

                break;
            }
        }

        if ($autre === null) {
            return null; // paire incomplète : ne devrait pas arriver, prudence
        }

        // MODE CLASSIQUE (lot E2) : « Any hero or monster landing on one of these entrances immediately moves to the other
        // entrance » — sans condition de salle découverte ; la salle d'arrivée se révèle au passage (`resoudreDeplacement()`).
        if (! $quete->estConstruite() && ! $this->salleDecouverte($quete, $quete->sallesDecouvertes(), $autre['x'], $autre['y'])) {
            return null;
        }

        if ($this->grille($quete, exceptPersonnageId: $personnage->id)->estOccupeeParFigure($autre['x'], $autre['y'])) {
            return null;
        }

        return ['x' => $autre['x'], 'y' => $autre['y']];
    }

    /**
     * TRAPPE DE TÉLÉPORTATION — le passage (`teleportation: 'contact'`, `degats_au_passage`).
     * « After a hero moves through it, they roll one combat die. If a skull is rolled, the hero
     * loses 1 Body Point » (F7539 p. 15 note A ; F4543 p. 22 note C). UN dé de combat, un crâne
     * fait perdre `degats_au_passage` PV de Body. Un monstre n'en jette aucun.
     *
     * Retourne null pour tout ce qui n'est pas une trappe au contact (tunnel de glace compris) : le
     * dé n'est jeté QUE quand la trappe a réellement porté le héros, jamais sur une simple entrée.
     *
     * @param  array{x: int, y: int}  $case  la case de l'entrée (le portail franchi)
     * @return array{nom: string, jet: string, degats: int}|null
     */
    private function passageDeTrappe(Quete $quete, array $case): ?array
    {
        $entree = $this->terrainSur($quete, (int) $case['x'], (int) $case['y']);

        if ($entree === null || ($entree['effet']['teleportation'] ?? null) !== 'contact') {
            return null;
        }

        $face = match ($this->des->deCombat()) {
            FaceDeCombat::BouclierBlanc => 'bouclier_blanc',
            FaceDeCombat::BouclierNoir => 'bouclier_noir',
            default => 'crane',
        };

        return [
            'nom' => (string) $entree['nom'],
            'jet' => $face,
            'degats' => $face === 'crane' ? (int) ($entree['effet']['degats_au_passage'] ?? 0) : 0,
        ];
    }

    /**
     * POTION DE VISION — révèle pièges ET portes secrètes en ligne de vue tant
     * que le buff vit. Les deux moitiés partent d'ici pour qu'elles ne puissent
     * pas se désynchroniser : la carte n'en promet pas une sans l'autre.
     */
    private function balayerClairvoyance(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat): void
    {
        if ($quete->carte === null || $etat->position_x === null
            || ! $this->sorts->aBuff($personnage, 'revele_pieges_et_portes_en_vue')) {
            return;
        }

        $grille = $this->grille($quete);
        $x = (int) $etat->position_x;
        $y = (int) $etat->position_y;

        $this->pieges->revelerEnVue($groupe, $quete->carte, $personnage, $grille, $x, $y);
        $this->portes->revelerSecretesEnVue($groupe, $quete->carte->refresh(), $personnage, $grille, $x, $y);
    }

    /** Tuiles de chausse-trappes posées sur cette carte. @return list<array{x: int, y: int}> */
    private function chausseTrappes(Quete $quete): array
    {
        return array_values((array) data_get($quete->carte?->grille, 'chausse_trappes', []));
    }

    /**
     * « Remove the tile from the board if a creature ends their turn on it. »
     *
     * Appelé à la fin du tour d'un héros et à la sortie du tour d'un monstre :
     * la carte parle d'une créature, sans distinguer.
     */
    private function retirerChausseTrappeSous(Quete $quete, ?int $x, ?int $y): bool
    {
        $carte = $quete->carte;

        if ($carte === null || $x === null || $y === null) {
            return false;
        }

        // Lot E4 : une chausse-trappe CACHÉE ne se retire jamais — elle se rétablit d'elle-même, cachée, après chaque pas.
        $restantes = array_values(array_filter(
            $this->chausseTrappes($quete),
            fn (array $t) => ($t['cachee'] ?? false) === true || (int) $t['x'] !== $x || (int) $t['y'] !== $y,
        ));

        if (count($restantes) === count($this->chausseTrappes($quete))) {
            return false;
        }

        $grille = (array) $carte->grille;
        $grille['chausse_trappes'] = $restantes;
        $carte->update(['grille' => $grille]);

        return true;
    }

    /**
     * Le sort qu'on vient de lancer échappe-t-il à l'épuisement ?
     *
     * Deux artefacts, deux économies opposées :
     *  - **Sceptre de Mémoire** : un dé de combat après chaque sort, bouclier
     *    noir (1 chance sur 6) → le sort reste disponible. Illimité, c'est le
     *    dé qui limite. Testé EN PREMIER, parce qu'il ne coûte rien : réussir
     *    ici évite de gaspiller la charge de l'anneau.
     *  - **Anneau de Sort** : une charge, aucun jet, le sort reste disponible.
     *    « cast one spell twice in the same Quest » — l'écart assumé est que le
     *    sort se choisit en le lançant, pas au début de la quête.
     *
     * `$payload` reçoit la trace de ce qui a joué : sans elle, le joueur verrait
     * son sort rester allumé sans comprendre pourquoi.
     *
     * @param  array<string, mixed>  $payload
     */
    private function preserverSort(Personnage $personnage, EtatPersonnageQuete $etat, array &$payload): bool
    {
        // ⚠ Le *Sceptre de Mémoire* tenait ici la première place : il tirait un
        // dé après chaque incantation et épargnait le sort sur un bouclier noir.
        // L'artefact était une invention du paquet fan Ye Olde Inn et a quitté
        // le catalogue le 2026-09-03 avec les quatre autres. Sa RÈGLE, elle,
        // avait survécu sur les talents `regain_sort`, avant qu'ils ne
        // deviennent `garde_sort_qui_tue` (2026-09-25, juste en dessous).
        // On retire donc la branche plutôt que de la laisser interroger un objet
        // que plus rien ne sème.
        // `garde_sort_qui_tue` (Chant runique de l'elfe, Appel de la forêt du
        // druide — René, 2026-09-25) : le sort qui ABAT un monstre n'est pas
        // épuisé. Il remplace l'ancien regain « un sort rendu à chaque monstre
        // abattu, sur un bouclier noir » : le dé disparaît, et c'est désormais
        // le sort LUI-MÊME, et lui seul, qui doit tuer — une mise à mort à
        // l'épée ne rend plus rien.
        // ⚠ Lu AVANT l'anneau : réussir sur un effet gratuit ne doit pas
        // brûler une charge rare (même ordre que l'ancien sceptre).
        $talent = $this->talents->noeud($personnage, 'garde_sort_qui_tue');

        if ($talent !== null && $this->sortAAbattuUnMonstre($payload)) {
            $payload['sort_preserve'] = 'talent';
            $payload['sort_preserve_par'] = $talent->nom;

            // Un talent qui s'active tout seul se VOIT (2026-09-25) — remplace
            // l'ancienne ligne « X reste disponible (Chant runique) » du fil,
            // qui disait la même chose sans jamais devenir le popup du contrat.
            $nomSort = $payload['sort']['nom'] ?? 'Le sort';
            $this->annonces->annoncer($personnage, $talent, "{$nomSort} reste disponible");

            return true;
        }

        // ANNEAU DE SORT (carte 2024, René 2026-11-05) : il garde le sort DÉCLARÉ au premier tour, une fois — plus le
        // premier sort lancé. `MoteurAnneauDeSort::garder()` dépense le second lancer.
        if (app(MoteurAnneauDeSort::class)->garder($personnage, $etat, (int) ($payload['sort']['id'] ?? 0))) {
            $payload['sort_preserve'] = 'anneau_de_sort';

            return true;
        }

        return false;
    }

    /**
     * Le sort qu'on vient de lancer a-t-il réduit un monstre à 0 PV ? Deux
     * formes de résultat : une cible unique (`cible.type` monstre +
     * `cible_vaincue`, `sortDegats()`) ou un rayon qui en traverse plusieurs
     * (`touches[]`, `rayonDeSort()`). Un héros abattu par un tir ami ne compte
     * pas : la carte parle de monstres.
     *
     * @param  array<string, mixed>  $payload
     */
    private function sortAAbattuUnMonstre(array $payload): bool
    {
        if (($payload['cible']['type'] ?? null) === 'monstre' && ! empty($payload['cible_vaincue'])) {
            return true;
        }

        foreach (is_array($payload['touches'] ?? null) ? $payload['touches'] : [] as $touche) {
            if (($touche['type'] ?? null) === 'monstre' && ! empty($touche['vaincu'])) {
                return true;
            }
        }

        // Une ZONE de dégâts (Morsure du Froid) : une figure qu'elle abat compte comme la cible qu'un sort abat.
        foreach (is_array($payload['resultats'] ?? null) ? $payload['resultats'] : [] as $resultat) {
            if (($resultat['cible']['type'] ?? null) === 'monstre' && ! empty($resultat['cible_vaincue'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dés d'attaque que l'arme oppose SPÉCIFIQUEMENT à cette créature, 0 si
     * elle n'a pas de clause contre elle (`des_attaque_contre`).
     *
     * Le test porte sur `nom_base`, le nom de CATALOGUE : le nom affiché est
     * habillé par l'IA (« Grull l'Éventreur »), donc une Lame des Esprits
     * cesserait de reconnaître les morts-vivants dès la première quête narrée.
     */
    private function desArmeContre(?Objet $arme, InstanceMonstre $instance): int
    {
        $clause = (array) ($arme?->effet['des_attaque_contre'] ?? []);

        if (! $this->nomBaseParmi($instance, (array) ($clause['noms'] ?? []))) {
            return 0;
        }

        return (int) ($clause['des'] ?? 0);
    }

    /**
     * Cette créature figure-t-elle dans la liste de noms d'une carte ?
     *
     * Trois effets nomment leurs cibles ainsi — la Lame des Esprits
     * (`des_attaque_contre`), le Fléau des Orques (`attaque_double_contre`) et
     * l'Eau bénite (`tue_creatures`) — et ils le faisaient chacun avec sa
     * propre copie de la comparaison.
     *
     * ⚠ Toujours `nom_base`, le nom de CATALOGUE, jamais `nomAffiche()` : le
     * second est habillé par l'IA à chaque quête, et l'eau bénite cesserait de
     * reconnaître un squelette dès la première partie narrée.
     *
     * @param  array<int, mixed>  $noms
     */
    private function nomBaseParmi(InstanceMonstre $instance, array $noms): bool
    {
        $noms = array_map('mb_strtolower', array_map('strval', $noms));

        return $noms !== []
            && in_array(mb_strtolower((string) $instance->monstre?->nom_base), $noms, true);
    }

    /**
     * L'arme accorde-t-elle une SECONDE attaque contre cette créature ?
     *
     * Fléau des Orques : « You may attack TWICE if you are fighting Orcs. » On
     * réutilise `etat.attaque_supplementaire`, le créneau que pose déjà la
     * Potion d'héroïsme — un second mécanisme aurait permis de cumuler deux
     * attaques bonus dans le même tour sans que rien ne l'ait voulu.
     */
    private function accorderSecondeAttaque(?Objet $arme, InstanceMonstre $instance, EtatPersonnageQuete $etat): bool
    {
        if (! $this->nomBaseParmi($instance, (array) ($arme?->effet['attaque_double_contre'] ?? []))) {
            return false;
        }

        if ((bool) $etat->attaque_supplementaire) {
            return false; // déjà une attaque bonus en réserve : pas de cumul
        }

        $etat->update(['attaque_supplementaire' => true]);

        return true;
    }

    /**
     * Retire de la main l'arme qui vient d'être LANCÉE.
     *
     * Une arme lancée est PERDUE, dague comprise : elle reste où elle tombe.
     *
     * Les dés d'attaque sont recalculés : le héros se retrouve à mains nues
     * s'il n'a rien d'autre, et il doit le voir immédiatement.
     *
     * @return array<string, mixed>
     */
    private function consommerArmeLancee(Personnage $personnage, ?Inventaire $ligne): array
    {
        if ($ligne === null) {
            return ['arme' => null];
        }

        $nom = $ligne->objet?->nom;
        $ligne->delete();

        $this->equipement->recalculerCombat($personnage->refresh());

        return ['arme' => $nom, 'perdue' => true];
    }

    /**
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreJet(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $attribut = $option['jet']['attribut'] ?? null;
        $difficulte = (int) ($option['jet']['difficulte'] ?? 0);

        if (! in_array($attribut, ['body', 'mind'], true) || $difficulte < 1 || $difficulte > 4) {
            throw ValidationException::withMessages(['option_id' => 'Option de jet invalide (attribut body|mind, difficulté 1-4).']);
        }

        // Lot K5e : une salle qu'on ne fouille pas (`regles.sans_fouille`) — le menu ne l'offre pas, le résolveur refuse.
        if (in_array($option['id'], self::OPTIONS_FOUILLE_ZONE, true) && $etat->position_x !== null
            && $quete->fouilleInterditeEn((int) $etat->position_x, (int) $etat->position_y)) {
            throw ValidationException::withMessages(['option_id' => 'Cette salle ne se fouille pas.']);
        }

        // `avantage_jet_mind` : +1 dé si le CONTEXTE proposé correspond à celui
        // d'un nœud acquis. La correspondance se fait sur `effet.contexte`, plus
        // sur le nom du nœud — une table `contexte => nom` ne connaissait que
        // les trois nœuds historiques, si bien que *Beau parleur* (barde),
        // *Prestance* (chevalier), *Méditation* (moine) et *Cartographe*
        // (explorateur) ne donnaient aucun dé.
        $contexte = $option['jet']['contexte'] ?? null;
        $bonusAvantage = $attribut === 'mind' && $contexte !== null
            ? $this->talents->valeur($personnage, 'avantage_jet_mind', ['contexte' => $contexte])
            : 0;

        $body = $attribut === 'body' ? $this->desDeBody($personnage) : null;
        $nbDes = ($body !== null ? $body['des'] : (int) $personnage->attribut_mind) + $bonusAvantage;
        $resultat = (new JetCompetence($this->des))->resoudre($nbDes, $difficulte);

        // PARLER À LA PIERRE (Moine, Style de la Terre) — la fouille ne peut
        // plus échouer.
        //
        // ⚠ Décision de portage, à dire clairement : la carte promet de
        // chercher pièges ET portes secrètes « en une seule action », or notre
        // « Fouiller la zone » fait déjà les deux depuis toujours (doc 14 §3.1)
        // — la technique ne vaudrait donc RIEN, un style dépensé pour ce que
        // tout le monde a gratuitement. Au plateau, en revanche, fouiller ne
        // demande aucun jet : Zargon répond, point. La réussite automatique est
        // la lecture la moins inventée de cet écart.
        $pierre = ($option['parametres']['style'] ?? null) === 'fouille_complete'
            ? $this->activerTechnique($personnage, $etat, 'fouille_complete')
            : null;

        if ($pierre !== null) {
            $resultat = $resultat->force();
        }

        // `relance_jet_mind_rate` (Esprit clair, moine) : une seule fois par
        // quête, un jet de Mind manqué est REJOUÉ intégralement. On ne relance
        // que sur un échec — dépenser la ressource sur une réussite serait la
        // perdre — et le premier jet reste publié dans le payload : le joueur
        // doit voir ce qui a été sauvé, sinon la capacité passe inaperçue.
        $relance = null;

        if ($attribut === 'mind' && ! $resultat->estReussi()
            && $this->talents->disponible($personnage, $etat, 'relance_jet_mind_rate')) {
            $this->talents->consommer($personnage, $etat, 'relance_jet_mind_rate');
            $relance = ['faces' => array_map(fn ($face) => $face->value, $resultat->faces)];
            $resultat = (new JetCompetence($this->des))->resoudre($nbDes, $difficulte);
        }

        // Modificateur de jet SANS événement propre (groupe 3, 2026-09-25) :
        // pas de popup, le jet qu'il a modifié porte `modificateurs`.
        $modificateursJet = $body['modificateurs'] ?? [];

        if ($bonusAvantage > 0) {
            $noeudAvantage = $this->talents->noeud($personnage, 'avantage_jet_mind', ['contexte' => $contexte]);

            if ($noeudAvantage !== null) {
                $modificateursJet[] = ['source' => $noeudAvantage->nom, 'valeur' => $bonusAvantage, 'sur' => 'mind'];
            }
        }

        $payload = [
            ...($pierre !== null ? ['style' => $pierre] : []),
            ...($relance !== null ? ['jet_relance' => $relance] : []),
            'type' => 'jet',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'attribut' => $attribut,
            'difficulte' => $difficulte,
            'des_lances' => $nbDes,
            'bonus_avantage_mind' => $bonusAvantage,
            'succes' => $resultat->succes,
            'issue' => $resultat->issue->value,
            'faces' => array_map(fn ($face) => $face->value, $resultat->faces),
            ...($modificateursJet !== [] ? ['modificateurs' => $modificateursJet] : []),
        ];

        // FOUILLE TENTÉE (lot E4 suite, *First Light* q. 7 : « If the heroes search for secret doors, move the chair… ») : une note
        // qui tire sur la RECHERCHE, réussie ou non. Signalée avant la réussite, qui garde sa propre règle pour ce qu'elle révèle.
        if (in_array($option['id'], self::OPTIONS_FOUILLE_ZONE, true) && $quete->carte !== null && $etat->position_x !== null) {
            $salleCherchee = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);
            if ($salleCherchee !== null) {
                app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::FOUILLE_ZONE_TENTEE, ['salle' => $salleCherchee], $personnage);
            }
        }

        // Fouille de la zone RÉUSSIE (doc 14 §3.1) : un seul jet de Mind révèle
        // les pièges cachés (doc 10 §3) ET les portes secrètes de la salle ou
        // du couloir du fouilleur, EN ENTIER, sans rayon ni ligne de vue (René,
        // 2026-09-27 — voir `ZoneFouille`). Une seule zone pour les deux.
        if (in_array($option['id'], self::OPTIONS_FOUILLE_ZONE, true) && $resultat->estReussi()
            && $quete->carte !== null && $etat->position_x !== null) {
            $zone = ZoneFouille::de((array) $quete->carte->grille, (int) $etat->position_x, (int) $etat->position_y);

            // NOTE DE QUÊTE (D7, lot K5g) : une salle dont une note attend CETTE fouille rend ce que la note dit, et le jet
            // ne révèle rien d'autre — le résultat imposé par l'auteur, comme la note de fouille de trésor.
            $salleIci = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);
            $notes = app(NotesDeQuete::class);

            if ($salleIci !== null && $notes->attend($quete, MotsClesQuete::FOUILLE_ZONE, ['salle' => $salleIci], $personnage)) {
                $jouees = $notes->signaler($quete, MotsClesQuete::FOUILLE_ZONE, ['salle' => $salleIci], $personnage);
                $payload['notes'] = array_column($jouees, 'repere');
                $payload['pieges_reveles'] = [];
                $payload['portes_revelees'] = [];
            } else {
                $payload['pieges_reveles'] = $this->pieges->revelerAutour($groupe, $quete->carte, $personnage, $zone);
                $payload['portes_revelees'] = $this->portes->revelerSecretesAutour($groupe, $quete->carte, $personnage, $zone);
            }

            // EMBUSCADES (mode classique, lot E2 — G1504 p. 4) : « uncovered when a hero searches for traps in the room or
            // corridor where they are located ». Annoncées au fil (`EmbuscadesClassiques`).
            app(\App\Partie\Classique\EmbuscadesClassiques::class)->parFouille($groupe, $quete, $personnage, $zone);

            // COFFRE PIÉGÉ de l'auteur (mode classique, lot E1) : la fouille des pièges de sa salle le trouve, note ou non —
            // il se désamorce ensuite (`Classique\CoffresPieges`).
            if ($salleIci !== null && ($coffre = app(\App\Partie\Classique\CoffresPieges::class)->decouvrir($quete->fresh(), $salleIci)) !== null) {
                $payload['coffre_piege_trouve'] = $coffre;
            }

            // GLYPHES (mode classique, lot K6) : « The first player to search for traps discovers the arcane glyphs » —
            // la même fouille, note ou non. Annoncés au fil.
            if ($salleIci !== null) {
                foreach (app(\App\Partie\Classique\Glyphes::class)->decouvrir($quete->fresh(), $salleIci, $personnage) as $annonce) {
                    app(TamponAnnonces::class)->annoncer($groupe, $annonce);
                }
            }
        }

        // ÉPREUVE (2026-08-24) : la tentative est dépensée QUOI QU'IL ARRIVE —
        // une par héros —, et l'effet ne s'applique qu'à la réussite — SAUF
        // l'Oracle (lot C), qui en produit un dans les deux cas : c'est
        // pourquoi `$succes` est désormais passé à `resoudreEpreuve()` plutôt
        // que de garder l'appel entier derrière `estReussi()`.
        if (isset($option['parametres']['epreuve']) && $quete->carte !== null) {
            $index = (int) $option['parametres']['epreuve'];

            // Menu PÉRIMÉ (butin déjà pris par un compagnon, ou épreuve déjà tentée
            // par ce héros) : le jet est lancé, mais RIEN n'est versé une seconde fois —
            // le fil dit « rien ne vient » (`JournalCombat::epreuve()`), jamais un 422.
            $avant = ($quete->carte->grille['epreuves'] ?? [])[$index] ?? [];
            $inerte = MoteurEpreuves::estEpuisee($avant) || MoteurEpreuves::dejaTentee($avant, (int) $personnage->id);

            $this->epreuves->marquerTentee($quete->carte, $index, (int) $personnage->id);

            $payload['epreuve'] = $option['parametres']['nom'] ?? null;

            $payload = [...$payload, ...($inerte ? [] : $this->resoudreEpreuve(
                $groupe, $quete->fresh()->load('carte'), $personnage, $etat, $index, $resultat->estReussi(),
            ))];
        }

        // MOBILIER FRACASSÉ : même règle de tentative, et la pièce cesse de
        // bloquer le mouvement ET la vue d'un seul geste (`FabriqueGrille`).
        if (isset($option['parametres']['mobilier']) && $quete->carte !== null) {
            $index = (int) $option['parametres']['mobilier'];
            $this->mobilier->marquerTentativeDestruction($quete->carte, $index, (int) $personnage->id);

            $payload['mobilier'] = $option['parametres']['nom'] ?? null;

            // LA DÉCISION, publiée dans les deux cas (lot E4, remarque 4) : seule une réussite (`estReussi()`) fracasse ;
            // un quasi-échec (`reussite_mixte`) tient, et la réponse doit le dire sans qu'on relise `succes` (un nombre de crânes).
            $payload['detruit'] = false;

            if ($resultat->estReussi()) {
                $payload = [...$payload, ...$this->fracasserMobilier(
                    $groupe, $quete->fresh()->load('carte'), $personnage, $etat, $index,
                )];
            }
        }

        // §2.5 — un jet RÉUSSI peut ne RIEN trouver : le narrateur ne voyait que
        // `issue: reussite` et écrivait une découverte inexistante (« elle décèle
        // des indices cruciaux ») pendant que le journal mécanique disait
        // « rien de suspect ». On distingue explicitement les deux.
        if (in_array($option['id'], self::OPTIONS_FOUILLE_ZONE, true)) {
            $payload['a_trouve'] = ($payload['pieges_reveles'] ?? []) !== []
                || ($payload['portes_revelees'] ?? []) !== []
                || isset($payload['coffre_piege_trouve']);

            // ISSUE sans ambiguïté (Morcar, 2026-10-09) : un jet RÉUSSI qui ne trouve
            // rien ne doit pas porter `issue: reussite`, que l'on lit comme une
            // découverte. Pour une fouille de zone, `issue` dit ce qui s'est passé à
            // la RECHERCHE : `reussite` = quelque chose a été trouvé (`a_trouve`),
            // `rien` = la recherche a réussi sans rien trouver, `echec` = le jet a
            // raté (inchangé). `succes` reste le résultat brut du dé.
            if (isset($payload['notes'])) {
                $payload['issue'] = 'note'; // la note a répondu (lot K5g) : ni « trouvé » ni « rien », ce qu'elle dit
            } elseif (! $payload['a_trouve'] && $payload['issue'] !== 'echec') {
                $payload['issue'] = 'rien';
            }
        }

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * Désamorcer un piège DÉTECTÉ adjacent (doc 10 §4) : réservé au Nain ou
     * au porteur d'un objet `permet_desamorcage` (Trousse à outils), jet de
     * Body difficulté 1 — succès : piège désarmé ; échec : il se déclenche
     * sur le désamorceur (choix MVP, question ouverte n°3).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDesamorcage(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        // FOURNAISE (salle dangereuse, « as if it were a trap ») : même verbe, même jet, même `desamorcage`, mais une
        // cible qui est un MEUBLE — l'option le dit (`parametres.mobilier`), jamais un piège à cette case.
        if (isset($option['parametres']['mobilier'])) {
            return $this->resoudreDesamorcageSalle($groupe, $quete, $personnage, $etat, $option, $acteur);
        }

        // COFFRE PIÉGÉ de l'auteur (mode classique, lot E1) : `parametres.coffre`, l'index de sa salle.
        if (isset($option['parametres']['coffre'])) {
            return $this->resoudreDesamorcageCoffre($groupe, $quete, $personnage, $etat, $option, $acteur);
        }

        $cible = $this->piegeCible($quete, $etat, $option);

        if (! $this->pieges->peutDesamorcer($personnage)) {
            throw ValidationException::withMessages([
                'option_id' => 'Désamorçage réservé au Nain ou au porteur d\'une trousse à outils.',
            ]);
        }

        if ($cible['etat'] !== MoteurPieges::ETAT_DETECTE) {
            throw ValidationException::withMessages([
                'option_id' => 'Une fosse ouverte ne se désamorce pas : il faut la sauter.',
            ]);
        }

        // Le menu n'offre pas ce que le résolveur refuse — et le résolveur le revalide (lot K5d : avant, seul le menu
        // lisait `desarmable: "non"`). MODE CLASSIQUE SEULEMENT : la branche `mode-classique` ne change rien au mode RPG
        // ni à l'arène (René, 2026-11-17).
        if (! $cible['desarmable'] && $groupe->estClassique()) {
            throw ValidationException::withMessages([
                'option_id' => 'Ce piège ne se désamorce pas : il faut le sauter.',
            ]);
        }

        // LAME BALANÇOIRE (Against the Ogre Horde p. 5) : procédure PROPRE à
        // ce piège, jamais le jet de Body ni le dé « sans outils » ci-dessous.
        // « The dwarf may automatically disarm a swinging blade trap once it
        // has been discovered. Any other hero with a tool kit may attempt to
        // disarm […] roll one combat die. If they roll a shield, they
        // successfully disarm the trap. If they roll a skull, the trap is
        // immediately triggered. »
        if (data_get($cible['piege']?->effet, 'desarmage_special') === MoteurPieges::DESARMAGE_LAME_BALANCIERE) {
            return $this->resoudreDesamorcageLameBalanciere($groupe, $quete, $personnage, $etat, $cible, $option, $acteur);
        }

        // Le jet lui-même (sans outils ou trousse) : `jetDesamorcage()`, PARTAGÉ avec la fournaise.
        ['reussi' => $reussi, 'detail' => $detailJet] = $this->jetDesamorcage($personnage, $quete);

        if ($reussi) {
            $this->pieges->changerEtat($quete->carte, $cible['index'], MoteurPieges::ETAT_DESARME);
        }

        $payload = [
            'type' => 'desamorcage',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'piege' => ['nom' => $cible['piege']?->nom ?? 'Piège', 'x' => $cible['x'], 'y' => $cible['y']],
            'succes' => $reussi,
            'desarme' => $reussi,
            ...$detailJet,
        ];

        // Échec (doc 10 §10 question n°3, résolue par le nœud nain Désamorçage) :
        // sans le nœud, le piège se déclenche sur le désamorceur (racial Nain /
        // Trousse à outils, tout le monde) ; AVEC le nœud, l'échec est sans
        // casse — le piège reste détecté, retentable.
        if (! $reussi && ! $this->talents->a($personnage, 'desamorcer_piege')) {
            $payload['declenchement'] = $this->pieges->declencher(
                $groupe, $quete->carte, $cible['index'], $personnage, $etat, 'desamorcage_rate',
            );

            // « Their turn immediately ends » (livret p. 14) : le désamorceur
            // n'est jamais SUR la case du piège (il agit depuis une case
            // adjacente), donc jamais de bloc à écarter ici — juste le tour
            // qui se ferme, comme pour les deux autres chemins de
            // déclenchement (voir `$finTourPiegeSol`) — sauf des lianes
            // ESQUIVÉES (`piege_esquive`) : le jet les a laissées sans prise.
            if (($payload['declenchement']['type'] ?? null) !== 'piege_esquive') {
                $this->finTourPiegeSol = true;
            }
        }

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * LE JET DE DÉSAMORÇAGE, un seul endroit (2026-10-23) : le piège (`resoudreDesamorcage()`) ET la fournaise
     * (`resoudreDesamorcageSalle()`) passent par lui.
     *
     * ⚠ DEUX RÉSOLUTIONS, et c'est le dos des cartes qui les sépare (René, 2026-08-22). Le Nain et l'Explorateur
     * « désamorcent sans outils » et n'échouent QUE sur un bouclier noir : un dé, une face perdante sur six. Tout le
     * monde d'autre passe par la trousse à outils et un jet de Body ordinaire.
     *
     * @return array{reussi: bool, detail: array<string, mixed>}
     */
    /**
     * Les dés d'un JET DE BODY de ce héros — le point de passage des cinq (épreuve ou action de Body, désamorçage, saut,
     * levier, poussée). La Potion de force y ajoute ses dés (`bonus_des_body`, René 2026-11-06 : « une potion de force
     * devrait aussi donner un bonus de 2 dés au test de force ») et se DÉPENSE ici, au moment où le jet les prend : ses
     * +2 dés vont au premier des deux, l'attaque ou ce jet. Le modificateur se publie sous le jet (`modificateurs`).
     *
     * @return array{des: int, modificateurs: list<array{source: string, valeur: int, sur: string}>}
     */
    private function desDeBody(?Personnage $personnage): array
    {
        if ($personnage === null) {
            return ['des' => 0, 'modificateurs' => []];
        }

        ['valeur' => $bonus, 'sources' => $sources] = $this->sorts->bonusJetBody($personnage);

        if ($bonus > 0) {
            $this->sorts->consommerBonusJetBody($personnage);
        }

        return [
            'des' => (int) $personnage->attribut_body + $bonus,
            'modificateurs' => $bonus > 0 ? [['source' => implode(', ', $sources), 'valeur' => $bonus, 'sur' => 'body']] : [],
        ];
    }

    private function jetDesamorcage(Personnage $personnage, Quete $quete): array
    {
        if (in_array($personnage->classe, MoteurPieges::SANS_OUTILS, true)) {
            $face = FaceDeCombat::depuisD6($this->des->d6());

            return [
                'reussi' => $face !== FaceDeCombat::BouclierNoir,
                'detail' => ['methode' => 'sans_outils', 'face' => $face->value],
            ];
        }

        // Plafond de Body (2026-08-24) : un seul endroit décide, même pour les deux jets historiques.
        $difficulte = DifficulteBody::plafonnee($quete, self::DIFFICULTE_DESAMORCAGE);

        $body = $this->desDeBody($personnage);
        $resultat = (new JetCompetence($this->des))->resoudre($body['des'], $difficulte);

        return [
            'reussi' => $resultat->estReussi(),
            'detail' => [
                'methode' => 'trousse',
                'attribut' => 'body',
                'difficulte' => $difficulte,
                'des_lances' => $body['des'],
                'issue' => $resultat->issue->value,
                'faces' => array_map(fn ($face) => $face->value, $resultat->faces),
                ...($body['modificateurs'] !== [] ? ['modificateurs' => $body['modificateurs']] : []),
            ],
        ];
    }

    /**
     * DÉSAMORCER UN COFFRE PIÉGÉ de l'auteur (mode classique, lot E1 — `Classique\CoffresPieges`). Le jet est celui de
     * tout piège (`jetDesamorcage()`) ; RÉUSSI, le coffre ne se déclenchera plus ; RATÉ, il se déclenche sur le désamorceur
     * (« crâne = déclenché », LR p. 19), sauf le nœud nain Désamorçage, comme un piège de sol. Le résolveur revalide sur
     * l'état vivant : le héros est dans la salle du coffre, le coffre est trouvé et encore armé, le héros sait désamorcer.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDesamorcageCoffre(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $salle = (int) $option['parametres']['coffre'];
        $coffres = app(\App\Partie\Classique\CoffresPieges::class);
        $coffre = $coffres->aDesamorcer($quete, $salle);

        if ($coffre === null || ! $this->pieges->peutDesamorcer($personnage) || $etat->position_x === null
            || $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y) !== $salle) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucun coffre piégé à désamorcer d\'ici, ou vous n\'en êtes pas capable.',
            ]);
        }

        ['reussi' => $reussi, 'detail' => $detailJet] = $this->jetDesamorcage($personnage, $quete);

        if ($reussi) {
            $coffres->desamorcer($quete, $coffre['salle']);
        }

        $payload = [
            'type' => 'desamorcage',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'piege' => ['nom' => $coffres->nom($coffre)],
            'coffre' => true,
            'succes' => $reussi,
            'desarme' => $reussi,
            ...$detailJet,
        ];

        if (! $reussi && ! $this->talents->a($personnage, 'desamorcer_piege')) {
            $payload['declenchement'] = $coffres->declencher($groupe, $quete, $personnage, $etat, $salle);
            $this->finTourPiegeSol = true;
        }

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * DÉSAMORCER UNE FOURNAISE (salle dangereuse, Spirit Queen's Torment q. 13 note A : « A hero can disarm the furnace
     * as if it were a trap »). Même couture que le piège : `jetDesamorcage()` pour le jet, et le menu n'offre l'option
     * qu'à un héros qui peut désamorcer (`MoteurPieges::peutDesamorcer()`). Le résolveur REVALIDE tout sur l'état vivant
     * (le meuble existe, il frappe encore, il est désarmable, et le héros est à son contact), par la même question que
     * le menu : `MoteurMobilier::salleDangereuseAdjacentes()`.
     *
     * Un échec n'a pas d'autre conséquence qu'un essai raté : la fournaise brûle déjà à chaque tour tant qu'elle n'est
     * pas désarmée, elle ne se « déclenche » pas à l'essai. Aucune fin de tour forcée (`$finTourPiegeSol` reste à faux).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDesamorcageSalle(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $x = (int) data_get($option, 'parametres.mobilier.x', -1);
        $y = (int) data_get($option, 'parametres.mobilier.y', -1);

        $adjacents = ($quete->carte !== null && $etat->position_x !== null)
            ? $this->mobilier->salleDangereuseAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y)
            : [];

        $meuble = collect($adjacents)->first(
            fn (array $danger) => (int) $danger['entree']['x'] === $x && (int) $danger['entree']['y'] === $y,
        );

        if (! $this->pieges->peutDesamorcer($personnage) || $meuble === null || ! $meuble['params']['desamorcable']) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucune fournaise à désamorcer d\'ici, ou vous n\'en êtes pas capable.',
            ]);
        }

        $jet = $this->jetDesamorcage($personnage, $quete);

        if ($jet['reussi']) {
            $this->mobilier->desarmer($quete->carte, (int) $meuble['index']);
        }

        $payload = [
            'type' => 'desamorcage_mobilier',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'mobilier' => ['nom' => $meuble['nom'], 'x' => $x, 'y' => $y],
            'succes' => $jet['reussi'],
            'desarme' => $jet['reussi'],
            ...$jet['detail'],
        ];

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * SALLE DANGEREUSE — le PRODUCTEUR des coups d'une forge ou d'une fournaise (2026-10-23), un seul pour les deux
     * moments (`MotsClesMobilier::MOMENT_FIN_DEPLACEMENT` ou `MOMENT_FIN_TOUR`, appelé par les deux seuls points de
     * passage : `resoudreDeplacement()` et la fermeture du tour dans `resoudre()`).
     *
     * Un héros debout qui se trouve DANS la salle d'un meuble actif de ce moment roule UN dé de combat, sans défense :
     * un crâne = 1 PV de Body (`MoteurPieges::resoudreDesCombat()`, le même dé que le piège à lances). « A hero … must
     * roll 1 combat die » : singulier PAR SALLE, pas par meuble — une salle, un dé, quel que soit le nombre de meubles
     * qui la chauffent. La classe épargnée (« except the dwarf ») retire le héros, sans retirer la salle.
     *
     * Annoncé par le tampon GÉNÉRIQUE (`TamponAnnonces::annoncer()`) : journalisé ET rendu dans le fil en direct, comme
     * tout effet automatique qu'aucune action ne retourne. Une case hors de toute salle (un couloir) ne frappe personne.
     */
    private function salleDangereuseFrappe(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        ?EtatPersonnageQuete $etat,
        string $moment,
    ): void {
        if ($etat === null || $etat->tombe || $etat->position_x === null || $quete->carte === null) {
            return;
        }

        $salle = Salles::indexDe((array) ($quete->carte->grille['salles'] ?? []), (int) $etat->position_x, (int) $etat->position_y);

        if ($salle === null) {
            return;
        }

        $frappants = array_values(array_filter(
            $this->mobilier->salleDangereuseDe($quete->carte, $salle, $moment),
            fn (array $danger) => ! MoteurMobilier::heroEpargne($danger['params'], $personnage),
        ));

        // Un héros déjà à 0 PV ne se fait plus frapper : la mort est déjà là.
        if ($frappants === [] || (int) $personnage->fresh()->pv_body <= 0) {
            return;
        }

        $meuble = $frappants[0];
        $jet = $this->pieges->resoudreDesCombat(1);
        // FIOLE D'ONGUENT (lot E2, Spirit Queen q. 13 B) : chaque point dépense d'abord une charge d'une pièce protectrice.
        $absorbes = 0;
        $charges = app(MoteurCharges::class);
        while ($absorbes < $jet['degats']) {
            $fiole = $personnage->inventaire()->with('objet')->get()->first(fn (Inventaire $l) => ! empty(((array) $l->objet?->effet)[MotsClesEquipement::PROTECTION_SALLE_DANGEREUSE] ?? null)
                && $charges->disponible($l));
            if ($fiole === null || ! $charges->consommer($fiole)) {
                break;
            }
            $absorbes++;
        }
        $subis = $jet['degats'] - $absorbes > 0
            ? $this->degats->infligerAHeros($personnage, $jet['degats'] - $absorbes, MoteurDegats::SOURCE_SALLE_DANGEREUSE, ['mobilier' => $meuble['nom']])
            : 0;
        $pvApres = (int) $personnage->fresh()->pv_body;
        $tombe = $pvApres === 0 && $subis > 0;

        if ($tombe) {
            $etat->update(['tombe' => true]); // C4 : occupe sa case, relevable
        }

        app(TamponAnnonces::class)->annoncer($groupe, [
            'type' => 'salle_dangereuse',
            'moment' => $moment,
            'mobilier' => ['nom' => $meuble['nom'], 'x' => (int) $meuble['entree']['x'], 'y' => (int) $meuble['entree']['y']],
            'personnage' => ['id' => $personnage->id, 'nom' => $personnage->nom],
            'faces' => $jet['faces'],
            'touches' => $jet['touches'],
            'degats' => $subis,
            ...($absorbes > 0 ? ['absorbes' => $absorbes] : []),
            'pv_body_apres' => $pvApres,
            'tombe' => $tombe,
        ], ['type' => 'personnage', 'id' => $personnage->id, 'nom' => $personnage->nom]);
    }

    /**
     * DÉSARMER un piège d'embrasement AMORCÉ en défaussant un sort d'Eau ou
     * *Tempête* (Magic Reference Chart, Wizards of Morcar, relu à l'image
     * 2026-10-08 : « If a hero in the room with a Fireburst token discards a
     * Tempest spell or any Water Spell, the trap is disarmed. »).
     *
     * Le menu ne publie l'option que si elle est légale (`MenuMoteur`) ; ici on
     * REVALIDE la même chose, sur l'état vivant : jeton encore amorcé dans la
     * zone du héros, sort connu, non épuisé cette quête, et de la bonne famille.
     * La liste portée par l'option est un whitelist, jamais une confiance.
     *
     * @return array<string, mixed>
     */
    private function resoudreDesarmerEmbrasement(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $index = (int) data_get($option, 'parametres.piege_index', -1);
        $sortId = (int) data_get($option, 'parametres.sort_id', 0);

        $jetonLegal = collect($this->pieges->jetonsEmbrasementLegaux($quete, $etat))
            ->contains(fn (array $jeton) => $jeton['index'] === $index);

        $sort = $personnage->sorts()->where('sorts.id', $sortId)->first();
        $sortLegal = $sort !== null
            && (bool) $sort->pivot->disponible
            && MoteurPieges::sortDesarmeEmbrasement($sort);

        if (! $jetonLegal || ! $sortLegal || $quete->carte === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucun piège d\'embrasement à désamorcer avec ce sort, d\'ici et maintenant.',
            ]);
        }

        // Journalisé par `MoteurPieges::desarmerEmbrasement()` (type `action`,
        // comme tout piège) : pas de seconde écriture ici.
        $payload = $this->pieges->desarmerEmbrasement($groupe, $quete->carte, $index, $personnage, $sort);

        return ['option_id' => $option['id'], ...$payload];
    }

    /**
     * LAME BALANÇOIRE (Against the Ogre Horde p. 5) — procédure de
     * désamorçage dédiée, appelée par `resoudreDesamorcage()` ci-dessus.
     *
     * « The dwarf may automatically disarm a swinging blade trap once it has
     * been discovered » : succès garanti, AUCUN dé — à la différence du
     * désamorçage « sans outils » (nain/explorateur, un dé, échec sur
     * bouclier noir seulement) qui reste la règle pour TOUS LES AUTRES
     * pièges. « Any other hero with a tool kit may attempt to disarm […] roll
     * one combat die. If they roll a shield, they successfully disarm the
     * trap. If they roll a skull, the trap is immediately triggered. » — un
     * SEUL dé de COMBAT, jamais un `JetCompetence` (ni Body, ni difficulté :
     * la carte ne connaît que crâne/bouclier).
     *
     * ⚠ Échec = déclenchement IMMÉDIAT ET SANS EXCEPTION (le texte ne connaît
     * pas de talent qui l'adoucirait, à la différence de la règle maison
     * « Désamorçage » qui épargne les AUTRES pièges) : `declencherZone()`
     * frappe TOUS les héros actuellement sur la zone, pas seulement le
     * désamorceur — la lame balaie qui qu'elle balaie, qu'il s'y trouve ou
     * non.
     *
     * @param  array{index: int, x: int, y: int, etat: string, piege: ?\App\Models\Piege}  $cible
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDesamorcageLameBalanciere(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $cible,
        array $option,
        array $acteur,
    ): array {
        $automatique = $personnage->classe === 'nain';

        if ($automatique) {
            $this->pieges->changerEtat($quete->carte, $cible['index'], MoteurPieges::ETAT_DESARME);

            $payload = [
                'type' => 'desamorcage',
                'option_id' => $option['id'],
                'libelle' => $option['libelle'] ?? null,
                'piege' => ['nom' => $cible['piege']?->nom ?? 'Piège', 'x' => $cible['x'], 'y' => $cible['y']],
                'succes' => true,
                'desarme' => true,
                'methode' => 'nain_automatique',
            ];

            Journal::ajouter($groupe, 'jet', $payload, $acteur);

            return $payload;
        }

        $face = FaceDeCombat::depuisD6($this->des->d6());
        $reussi = ! $face->estCrane();

        $payload = [
            'type' => 'desamorcage',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'piege' => ['nom' => $cible['piege']?->nom ?? 'Piège', 'x' => $cible['x'], 'y' => $cible['y']],
            'succes' => $reussi,
            'desarme' => $reussi,
            'methode' => 'trousse_de_combat',
            'face' => $face->value,
        ];

        if ($reussi) {
            $this->pieges->changerEtat($quete->carte, $cible['index'], MoteurPieges::ETAT_DESARME);
        } else {
            $payload['declenchement'] = $this->pieges->declencherZone(
                $groupe, $quete->carte, $cible['index'], $personnage, $etat, 'desamorcage_rate',
            );

            // « Their turn immediately ends » (même convention que les trois
            // pièges de sol, livret p. 14) : le désamorceur n'est pas
            // forcément DANS la zone, mais c'est bien SON tour qui se ferme.
            $this->finTourPiegeSol = true;
        }

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * La relance conditionnée à une FACE que l'arme employée accorde, s'il y en
     * a une — *Serre du Corbeau* (`relance_des_attaque_sur_face`).
     *
     * ⚠ « On your turn » : la carte réserve la relance au tour de son porteur.
     * Une riposte hors tour frappe donc sans elle — c'est écrit sur la carte, et
     * c'est la seule différence entre les deux frappes.
     *
     * @param  array<string, mixed>  $meta
     * @return array{face: ?FaceDeCombat, nombre: int}
     */
    private function relanceParFace(?Objet $arme, array $meta): array
    {
        $declare = ($arme?->effet ?? [])[MotsClesEquipement::RELANCE_DES_ATTAQUE_SUR_FACE] ?? null;

        if ($declare === null || ! empty($meta['riposte'])) {
            return ['face' => null, 'nombre' => 0];
        }

        $face = FaceDeCombat::tryFrom((string) (is_array($declare) ? ($declare['face'] ?? '') : $declare));

        return [
            'face' => $face,
            'nombre' => max(1, (int) (is_array($declare) ? ($declare['nombre'] ?? 1) : 1)),
        ];
    }

    /**
     * La paire de *Bottes de Lièvre* que cette option prétend employer, ou
     * `null` si le héros saute à la force du poignet.
     *
     * ⚠ L'id vient du CLIENT : on revérifie que la ligne est bien au héros,
     * qu'elle porte bien la clé, et que sa fenêtre du tour est ouverte. Sans
     * cela n'importe quel client bondirait par-dessus n'importe quel piège en
     * envoyant un id au hasard — la leçon de `parametres.cibles`.
     *
     * @param  array<string, mixed>  $option
     */
    private function bottesDeSaut(
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
    ): ?Inventaire {
        $id = (int) data_get($option, 'parametres.bottes', 0);

        if ($id <= 0) {
            return null;
        }

        $ligne = $personnage->inventaire()->with('objet')->whereKey($id)->first();

        if ($ligne === null
            || empty(($ligne->objet?->effet ?? [])[MotsClesEquipement::SAUT_PIEGE_DE_COMBAT])
            || ! $this->charges->utilisable($ligne, $etat)) {
            throw ValidationException::withMessages([
                'option_id' => 'Ces bottes ne peuvent pas te faire bondir maintenant.',
            ]);
        }

        return $ligne;
    }

    /**
     * LA CASE D'ARRIVÉE d'un saut ordinaire (René, 2026-11-07 : « il faudrait tout le temps choisir la destination
     * quand on saute ») : l'entrée choisie dans `parametres.arrivees` — la liste blanche du menu, relue ici, jamais
     * recalculée sur le client (`MoteurPieges::arriveesDeSaut()`). Sans choix (un client d'avant cette liste, un test) :
     * tout droit si c'est permis, sinon la seule arrivée offerte ; plusieurs arrivées et pas de choix → 422.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $cible
     * @return array{x: int, y: int}
     */
    private function arriveeChoisie(Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $parametres, array $cible): array
    {
        $droit = ['x' => 2 * $cible['x'] - (int) $etat->position_x, 'y' => 2 * $cible['y'] - (int) $etat->position_y];
        $arrivees = (array) data_get($option, 'parametres.arrivees', []);

        if ($arrivees === []) {
            return $droit;
        }

        if (($parametres['cle'] ?? '') !== '') {
            $entree = $this->entreeChoisie($option, $parametres, 'arrivees');

            return ['x' => (int) $entree['x'], 'y' => (int) $entree['y']];
        }

        foreach ($arrivees as $a) {
            if ((int) $a['x'] === $droit['x'] && (int) $a['y'] === $droit['y']) {
                return $droit;
            }
        }

        if (count($arrivees) === 1) {
            return ['x' => (int) $arrivees[0]['x'], 'y' => (int) $arrivees[0]['y']];
        }

        throw ValidationException::withMessages([
            'parametres' => 'Choix requis : parametres.cle doit désigner la case d\'arrivée.',
        ]);
    }

    /**
     * DESCENDRE DANS UNE FOSSE OUVERTE (René, 2026-11-07 : « on devrait pouvoir tomber dans le trou si on le veut ») —
     * First Light p. 9 : « you must voluntarily fall into the pit (suffering damage) and do combat with the monster from
     * in the pit ». Le pas est le MOUVEMENT du tour ; la chute fait les dégâts de la fosse, par son déclenchement
     * ordinaire (`MoteurPieges::declencher()`, annonces comprises) ; l'ACTION reste — c'est tout l'intérêt. Revalide ce
     * que le menu a offert : fosse ouverte ordinaire, au contact. Occupée ou non : une fosse se PARTAGE (First Light p. 7),
     * comme le saut raté y pose déjà le héros.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDescenteFosse(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $x = (int) data_get($option, 'parametres.piege.x', -1);
        $y = (int) data_get($option, 'parametres.piege.y', -1);
        $index = null;

        foreach ((array) ($quete->carte->grille['pieges'] ?? []) as $i => $entree) {
            if ((int) $entree['x'] === $x && (int) $entree['y'] === $y) {
                $index = $i;
                break;
            }
        }

        $entree = $index === null ? null : $quete->carte->grille['pieges'][$index];

        if ($entree === null
            || ($entree['etat'] ?? null) !== MoteurPieges::ETAT_FOSSE_OUVERTE
            || isset($entree['groupe_id'])
            || ! $this->pieges->estFosse(Piege::find($entree['piege_id']))
            || $etat->a_deplace
            || ! Grille::sontAdjacentes((int) $etat->position_x, (int) $etat->position_y, $x, $y, carte: $quete->carte)) {
            throw ValidationException::withMessages([
                'option_id' => 'Impossible de descendre dans cette fosse : il faut une fosse ouverte, au contact.',
            ]);
        }

        $etat->update(['position_x' => $x, 'position_y' => $y, 'a_deplace' => true, 'deplacement_restant' => 0]);

        $chute = $this->pieges->declencher($groupe, $quete->carte, $index, $personnage, $etat->fresh(), 'descente');

        $payload = [
            'type' => 'descente_fosse',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'piege' => ['nom' => Piege::find($entree['piege_id'])?->nom ?? 'Fosse', 'x' => $x, 'y' => $y],
            'declenchement' => $chute,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * SAUTER DANS LA SALLE EN CONTREBAS (lot E2, *Prophecy of Telor* q. 9 C : « A hero may jump into the room below but loses
     * 1 Body Point ») — `Classique\SalleEnContrebas`. Revalide la case contre la liste LIVE (`sauts()`), pose le héros, prend
     * le mouvement du tour, puis le point de Corps (`MoteurDegats`, réductions comprises) ; à 0, il tombe. L'action reste.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSautContrebas(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $case = ['x' => (int) data_get($option, 'parametres.case.x', -1), 'y' => (int) data_get($option, 'parametres.case.y', -1)];

        if ($etat->a_deplace || ! in_array($case, app(\App\Partie\Classique\SalleEnContrebas::class)->sauts($quete, $etat), true)) {
            throw ValidationException::withMessages([
                'option_id' => 'Impossible de sauter là : il faut se tenir sur la galerie, au-dessus d\'une case libre de la salle.',
            ]);
        }

        $etat->update(['position_x' => $case['x'], 'position_y' => $case['y'], 'a_deplace' => true, 'deplacement_restant' => 0]);
        $perdus = $this->degats->infligerAHeros($personnage, \App\Partie\Classique\SalleEnContrebas::DEGATS, MoteurDegats::SOURCE_SAUT_CONTREBAS);
        if ((int) $personnage->fresh()->pv_body === 0) {
            $etat->update(['tombe' => true]);
        }

        $payload = [
            'type' => 'saut_contrebas',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'nom' => (string) $personnage->nom,
            'x' => $case['x'],
            'y' => $case['y'],
            'pv_body_perdus' => $perdus,
            'tombe' => (bool) $etat->fresh()->tombe,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Franchir un piège DÉTECTÉ franchissable adjacent — Fosse, ou Chute de
     * blocs pas encore tombée (doc 10 §4, livret p. 14) : jet de Body
     * difficulté 2 (départ playtest) — succès : le héros atterrit de l'autre
     * côté (case libre exigée) ; échec : chute, effet de la fosse, le héros
     * reste sur sa case.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreFranchissement(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
        array $parametres = [],
    ): array {
        // FOSSE LONGUE (*The Mage of the Mirror* p. 6) : le saut PAR LE BOUT a sa propre liste (`MoteurFosseLongue`) — son
        // coût (trois cases), sa réception et sa case de chute y sont lus, jamais recalculés ici. Le dé de saut, la chute
        // et l'annonce qui suivent sont COMMUNS aux deux sauts.
        $longue = ($option['parametres']['saut'] ?? null) === 'long';
        $saut = null;
        $cout = self::COUT_FRANCHISSEMENT;

        if ($longue) {
            $saut = MoteurFosseLongue::sautLongLegal($quete, $personnage, $etat, $option);

            if ($saut === null) {
                throw ValidationException::withMessages([
                    'option_id' => 'Impossible de sauter par le bout de la fosse : il faut une fosse connue, deux cases de '
                        .'déplacement de plus, et une case libre de l\'autre côté.',
                ]);
            }

            $cout = (int) $saut['cout'];
            $cible = ['x' => $saut['coule']['x'], 'y' => $saut['coule']['y'], 'index' => $saut['index'], 'piege' => Piege::find($saut['piege_id'])];
            $bottes = null;
        } else {
            $cible = $this->piegeCible($quete, $etat, $option);

            // BOTTES DE LIÈVRE : « To jump over one discovered trap per turn, roll
            // anything but a black shield on 1 combat die. »
            //
            // ⚠ Deux règles dans une phrase, et il fallait les deux : la CIBLE
            // s'élargit de « une fosse » à tout piège découvert, et le JET cesse
            // d'être un test de Body à difficulté. N'en porter qu'une aurait donné
            // des bottes qui ne servent presque jamais (la moitié des pièges du
            // catalogue ne sont pas des fosses) ou qui sautent tout sans risque.
            $bottes = $this->bottesDeSaut($personnage, $etat, $option);

            if ($bottes === null && ! $this->pieges->estFranchissable($cible['piege'])) {
                throw ValidationException::withMessages([
                    'option_id' => 'Ce piège ne se saute pas : il faut le désamorcer.',
                ]);
            }

            // Un saut ordinaire qui atterrirait sur une AUTRE case de la même fosse longue n'est pas un saut au-dessus d'UN
            // piège : c'est le saut par le bout, et il se prend par le bout (`MoteurFosseLongue::sautCourtAtterritSurLaFosse()`).
            if (MoteurFosseLongue::sautCourtAtterritSurLaFosse($quete->carte, $cible['x'], $cible['y'], (int) $etat->position_x, (int) $etat->position_y)) {
                throw ValidationException::withMessages([
                    'option_id' => 'Ce saut atterrirait dans la même fosse : il faut la prendre par le bout.',
                ]);
            }
        }

        // Sauter FAIT PARTIE DU MOUVEMENT (E3) : le saut se paie sur les points
        // de déplacement restants du tour (héros → fosse → réception = 2 cases ;
        // le saut par le bout, deux cases de fosse + la réception = 3).
        $totalTour = (int) ($etat->deplacement_tour ?? $quete->groupe->socleDeDeplacement($personnage)['base']);
        ['restant' => $restant] = $this->pointsDeplacement($personnage, $etat, $totalTour);

        if ($restant < $cout) {
            throw ValidationException::withMessages([
                'option_id' => $longue
                    ? "Pas assez de déplacement restant pour sauter par le bout de la fosse ({$cout} cases)."
                    : 'Pas assez de déplacement restant pour sauter par-dessus le piège.',
            ]);
        }

        // Case de réception : le prolongement de l'élan, de l'autre côté de
        // la fosse (héros → fosse → réception, alignés) ; pour le saut par le
        // bout, celle que la liste a déjà vérifiée.
        $arrivee = $longue ? $saut['vers'] : $this->arriveeChoisie($quete, $personnage, $etat, $option, $parametres, $cible);

        if (! $this->grille($quete, exceptPersonnageId: $personnage->id)
            ->estTraversable($arrivee['x'], $arrivee['y'])) {
            throw ValidationException::withMessages([
                'option_id' => 'Impossible de franchir : la case de réception n\'est pas libre.',
            ]);
        }

        // DRAGON BONDISSANT (Moine, Style de l'Air) — « Automatically succeed
        // when jumping over a trap. » Le jet a QUAND MÊME lieu : il ne décide
        // plus, mais le joueur voit ses dés, et le fil du combat garde la trace
        // de ce que le style vient de lui épargner.
        $dragon = ($option['parametres']['style'] ?? null) === 'saut_piege_automatique'
            ? $this->activerTechnique($personnage, $etat, 'saut_piege_automatique')
            : null;

        $payload = [
            'type' => 'franchissement',
            ...($dragon !== null ? ['style' => $dragon] : []),
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'piege' => ['nom' => $cible['piege']?->nom ?? 'Fosse', 'x' => $cible['x'], 'y' => $cible['y']],
        ];

        if ($bottes !== null) {
            // UN dé de combat, et seul le bouclier noir échoue : cinq chances
            // sur six, là où le jet de Body en offre au mieux trois sur six.
            // C'est ce que la carte achète — la fenêtre « une fois par tour »
            // est ce qui l'empêche d'effacer les pièges du donjon.
            $face = $this->des->desCombat(1)[0];
            $franchi = $face !== FaceDeCombat::BouclierNoir;

            $this->charges->consommerUsage($bottes, $etat);

            $payload += [
                'objet' => $bottes->objet?->nom,
                'des_lances' => 1,
                'faces' => [$face->value],
                'succes' => $franchi,
                'franchi' => $franchi,
            ];
        } elseif ($longue) {
            // FOSSE LONGUE (p. 6) : « The hero then rolls one combat die. A black shield means the hero has jumped across
            // safely » — le MÊME dé et la même face que le saut des sables (`MoteurSables::resoudreSaut()`), la face étant
            // celle du catalogue (`saut_long.face`). Jamais un jet de Body : le petit côté, lui, reste le saut ordinaire.
            $requise = FaceDeCombat::tryFrom((string) $saut['face'])
                ?? throw new \LogicException('Une fosse longue doit déclarer saut_long.face (une face de FaceDeCombat).');
            $face = $this->des->desCombat(1)[0];
            $franchi = $face === $requise;

            $payload += [
                'saut' => 'long',
                'face_requise' => $requise->value,
                'des_lances' => 1,
                'faces' => [$face->value],
                'succes' => $franchi,
                'franchi' => $franchi,
            ];
        } else {
            $difficulteSaut = DifficulteBody::plafonnee($quete, self::DIFFICULTE_FRANCHISSEMENT);

            $body = $this->desDeBody($personnage);
            $resultat = (new JetCompetence($this->des))->resoudre($body['des'], $difficulteSaut);

            // Potion de dextérité : « or guarantees one successful pit jump ».
            // Même traitement que le Dragon bondissant, et pour la même raison :
            // le jet reste visible, il cesse seulement de décider.
            // ⚠ La FOSSE seule, comme le dit la carte : depuis que la Chute de
            // blocs se saute aussi (2026-09-27), la potion ne doit pas s'y étendre.
            $dexterite = $this->pieges->estFosse($cible['piege'])
                && $this->sorts->aBuff($personnage, 'saut_fosse_automatique');

            if ($dragon !== null || $dexterite) {
                $resultat = $resultat->force();
            }

            $franchi = $resultat->estReussi();

            $payload += [
                'attribut' => 'body',
                'difficulte' => $difficulteSaut,
                'des_lances' => $body['des'],
                ...($body['modificateurs'] !== [] ? ['modificateurs' => $body['modificateurs']] : []),
                'succes' => $resultat->succes,
                'issue' => $resultat->issue->value,
                'faces' => array_map(fn ($face) => $face->value, $resultat->faces),
                'franchi' => $franchi,
            ];
        }

        if ($franchi) {
            // Saut réussi : on paie les cases du saut (2, ou 3 par le bout) ; s'il reste des points, le héros
            // peut CONTINUER son mouvement après avoir sauté (E1/E3).
            $restantApres = max(0, $restant - $cout);

            $etat->update([
                'position_x' => $arrivee['x'],
                'position_y' => $arrivee['y'],
                'deplacement_restant' => $restantApres,
                'a_deplace' => $restantApres <= 0,
            ]);

            // Œil du mineur : détection automatique autour de la réception.
            $this->pieges->detecterAdjacents($groupe, $quete->carte, $personnage, $arrivee['x'], $arrivee['y']);
            // Même rythme pour les portes secrètes : le talent qui les détecte
            // se lit à l'arrivée, comme l'Œil du mineur.
            $this->portes->detecterSecretesAdjacentes($groupe, $quete->carte, $personnage, $arrivee['x'], $arrivee['y']);

            $payload['vers'] = $arrivee;
            $payload['deplacement_restant'] = $restantApres;
        } else {
            // Chute : le héros atterrit SUR le piège et le déclenche — la
            // fosse persistante demeure en jeu (doc 10 §5), la Chute de blocs
            // devient un bloc. La course s'arrête là : le mouvement est terminé.
            $provenance = ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];

            $etat->update([
                'position_x' => $cible['x'],
                'position_y' => $cible['y'],
                'deplacement_restant' => 0,
                'a_deplace' => true,
            ]);

            $declenchement = $this->pieges->declencher(
                $groupe, $quete->carte, $cible['index'], $personnage, $etat, 'franchissement_rate',
            );
            $payload['declenchement'] = $declenchement;
            $payload['vers'] = ['x' => $cible['x'], 'y' => $cible['y']];
            $payload['deplacement_restant'] = 0;

            // LIANES AGRIPPANTES ESQUIVÉES (p. 4 : « they successfully dodge the
            // vines and may continue their movement ») : le saut raté a bien
            // posé le héros sur la case, mais les lianes n'ont rien pris — ni
            // dégât, ni tour clos. Il garde ce qui lui restait de déplacement,
            // moins le saut déjà payé.
            if (($declenchement['type'] ?? null) === 'piege_esquive') {
                $restantApres = max(0, $restant - $cout);

                $etat->update(['deplacement_restant' => $restantApres, 'a_deplace' => $restantApres <= 0]);
                $payload['deplacement_restant'] = $restantApres;
            } elseif (! empty($declenchement['bloc_permanent']) && ! $etat->tombe) {
                // « Their turn immediately ends » (livret p. 14). Mais une Chute de
                // blocs ratée laisse le héros DEBOUT SUR LE BLOC (2026-09-27, elle
                // se saute désormais — et les Bottes de Lièvre sautaient déjà tout
                // piège découvert) : il doit d'abord s'écarter, exactement comme
                // après l'avoir déclenchée en marchant (`resoudreDeplacement()`).
                // C'est ce choix qui fermera son tour.
                $etat->update([
                    'piege_a_ecarter' => $this->pieges->casesEcart(
                        $quete->carte, $personnage, $provenance, ['x' => $cible['x'], 'y' => $cible['y']],
                    ),
                ]);
            } else {
                $this->finTourPiegeSol = true;
            }
        }

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * SAUTER PAR-DESSUS LES SABLES MOUVANTS (F7539 p. 29) — la règle est dans
     * `MoteurSables`; ce corps ne fait que ce qui appartient au RÉSOLVEUR : lui
     * fournir les points de déplacement restants (`pointsDeplacement()` lui est privé),
     * clore le tour si l'échec l'exige, et — comme après une fosse franchie — laisser
     * l'Œil du mineur et la détection des portes secrètes se faire autour de la réception.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSautSables(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $totalTour = (int) ($etat->deplacement_tour ?? $quete->groupe->socleDeDeplacement($personnage)['base']);
        ['restant' => $restant] = $this->pointsDeplacement($personnage, $etat, $totalTour);

        $payload = $this->sables()->resoudreSaut($groupe, $quete, $personnage, $etat, $option, $restant, $acteur);
        $this->finTourSables = ! empty($payload['fin_de_tour']);

        if (! empty($payload['franchi'])) {
            $this->pieges->detecterAdjacents($groupe, $quete->carte, $personnage, (int) $payload['vers']['x'], (int) $payload['vers']['y']);
            $this->portes->detecterSecretesAdjacentes($groupe, $quete->carte, $personnage, (int) $payload['vers']['x'], (int) $payload['vers']['y']);
        }

        return $payload;
    }

    /**
     * Abandonner un objet aux sables — le dernier (ou la chute faute d'objet) ferme le tour.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDefausseSables(
        Groupe $groupe,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $payload = $this->sables()->resoudreDefausse($groupe, $personnage, $etat, $option, $parametres, $acteur);
        $this->finTourSables = ! empty($payload['fin_de_tour']);

        return $payload;
    }

    /**
     * Se hisser hors des sables, sur la case d'en face — créneau `tour`.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSortieSables(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $payload = $this->sables()->resoudreSortie($groupe, $quete, $personnage, $etat, $option, $acteur);

        $this->pieges->detecterAdjacents($groupe, $quete->carte, $personnage, (int) $payload['vers']['x'], (int) $payload['vers']['y']);
        $this->portes->detecterSecretesAdjacentes($groupe, $quete->carte, $personnage, (int) $payload['vers']['x'], (int) $payload['vers']['y']);

        return $payload;
    }

    /**
     * S'ÉCARTER DU BLOC (Chute de blocs déclenchée, livret p. 14, 2026-09-24) :
     * le SEUL choix qu'un héros debout sur le bloc peut encore faire — voir
     * `MenuMoteur::generer()`, qui n'offre plus que `s_ecarter_du_bloc` tant
     * que `etat_personnage_quete.piege_a_ecarter` est posé.
     *
     * ⚠ La liste blanche revalidée ici est `option['parametres']['cases']` —
     * celle de l'OPTION du dernier menu, pas une reconstruction depuis la
     * colonne (une règle, un point de passage : la colonne alimente l'option,
     * l'option est ce que le résolveur revérifie, exactement comme
     * `parametres.cibles` ailleurs). Une case hors liste est un 422 : le
     * livret n'offre que reculer (toujours libre) et avancer (si praticable),
     * jamais une troisième case.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreEcartDuBloc(
        Groupe $groupe,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $x = (int) ($parametres['x'] ?? -1);
        $y = (int) ($parametres['y'] ?? -1);

        $cases = (array) ($option['parametres']['cases'] ?? []);
        $choisie = null;

        foreach ($cases as $candidate) {
            if ((int) ($candidate['x'] ?? null) === $x && (int) ($candidate['y'] ?? null) === $y) {
                $choisie = $candidate;
                break;
            }
        }

        if ($choisie === null) {
            throw ValidationException::withMessages([
                'parametres' => 'Cette case ne fait pas partie de celles proposées pour s\'écarter du bloc.',
            ]);
        }

        // Relevé un tour plus tard (`apres_chute`), la case a pu être prise entre-temps : on ne s'arrête jamais sur une figure.
        if (! FabriqueGrille::pour($etat->quete, exceptPersonnageId: $etat->personnage_id)->estTraversable($x, $y)) {
            throw ValidationException::withMessages([
                'parametres' => 'Cette case n\'est plus libre.',
            ]);
        }

        $etat->update([
            'position_x' => $x,
            'position_y' => $y,
            'piege_a_ecarter' => null,
        ]);

        $payload = [
            'type' => 's_ecarter_du_bloc',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'bloc' => (array) ($option['parametres']['bloc'] ?? []),
            'vers' => ['x' => $x, 'y' => $y],
            'sens' => (string) ($choisie['sens'] ?? ''),
        ];

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * VENTS DE COULOIR (*Spirit Queen's Torment* q. 12 « The Tower of Air », livret G0053 p. 15 ; lot H des restes, 2026-10-29) :
     * un héros qui TERMINE son mouvement sur un couloir venté lance UN dé de combat. Bouclier (blanc ou noir) : il choisit la
     * direction de sa poussée de 2 cases (`pousse_heros`, un CHOIX EN ATTENTE : `etat.vent_choix`). Crâne : Zargon la choisit
     * (`pousse_zargon`, déterministe, `MoteurVents::directionDeZargon()`) et la poussée est immédiate. Le dé se lit dans `sur` de la
     * tuile, jamais un nom de face en dur. Un seul dé par déplacement : la poussée n'enchaîne pas un second dé, même sur un autre vent.
     * Le monstre ne lance rien : « when a HERO ends their movement ».
     *
     * Retourne la trace publiée (`payload['vent']`), ou null si la case n'est pas un vent.
     *
     * @param  array{x: int, y: int}  $arrivee
     * @param  array{x: int, y: int}  $depart
     * @return array<string, mixed>|null
     */
    private function ventDeFinDeMouvement(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $arrivee, array $depart): ?array
    {
        if ((int) $arrivee['x'] === (int) $depart['x'] && (int) $arrivee['y'] === (int) $depart['y']) {
            return null; // rien n'a été parcouru : on ne termine pas un mouvement
        }

        if ($etat->tombe) {
            return null; // un héros à terre (un piège du trajet l'a abattu) ne choisit ni ne subit plus de poussée
        }

        $entree = $this->terrainSur($quete, (int) $arrivee['x'], (int) $arrivee['y']);
        $sur = (array) ($entree['effet']['sur'] ?? []);

        $casesHeros = (int) ($sur['bouclier_blanc']['pousse_heros'] ?? $sur['bouclier_noir']['pousse_heros'] ?? 0);
        $casesZargon = (int) ($sur['crane']['pousse_zargon'] ?? 0);

        if ($casesHeros < 1 && $casesZargon < 1) {
            return null; // pas un vent : une case de sol, ou une tuile d'un autre registre
        }

        $face = match ($this->des->deCombat()) {
            FaceDeCombat::BouclierBlanc => 'bouclier_blanc',
            FaceDeCombat::BouclierNoir => 'bouclier_noir',
            default => 'crane',
        };

        $vers = ['x' => (int) $arrivee['x'], 'y' => (int) $arrivee['y']];
        $grille = $this->deplacement->grille($quete, $personnage);
        $vents = app(MoteurVents::class);

        // BOUCLIER : le héros choisit. La liste blanche est décidée ICI, au dé, et revalidée au choix.
        if ($face !== 'crane') {
            $directions = $vents->directions($grille, $vers['x'], $vers['y'], $casesHeros);

            if ($directions === []) {
                return ['face' => 'bouclier', 'etat' => 'sans_effet', 'vers' => $vers];
            }

            $etat->update(['vent_choix' => ['x' => $vers['x'], 'y' => $vers['y'], 'cases' => $casesHeros, 'directions' => $directions]]);

            return ['face' => 'bouclier', 'etat' => 'choix', 'cases' => $casesHeros, 'directions' => $directions, 'vers' => $vers];
        }

        // CRÂNE : Zargon choisit, sur les seuls monstres VIVANTS (actifs et posés sur la carte).
        $monstres = $quete->instancesMonstres()->where('etat', 'actif')->whereNotNull('position_x')->get()
            ->map(fn ($instance) => ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y])
            ->values()->all();

        $direction = $vents->directionDeZargon($grille, $vers['x'], $vers['y'], $casesZargon, $monstres);

        if ($direction === null) {
            return ['face' => 'crane', 'etat' => 'sans_effet', 'vers' => $vers];
        }

        $poussee = $this->pousserDuVent($groupe, $quete, $personnage, $etat, $vers, $direction, $casesZargon);

        return [
            'face' => 'crane',
            'etat' => 'zargon',
            'direction' => $direction,
            'cases' => $casesZargon,
            'depart' => $vers,
            'vers' => $poussee['vers'],
            'pieges' => $poussee['pieges'],
            'degats' => $poussee['degats'],
            'terrain_jets' => $poussee['jets'],
        ];
    }

    /**
     * LA POUSSÉE, appliquée une fois (VENTS DE COULOIR, lot H des restes) : la géométrie vient de `MoteurVents::poussee()`, les
     * règles des cases traversées sont les NÔTRES — un piège se déclenche au pas (`controlerChemin()`), une rivière ou un
     * brasier blesse (`saignerSurRiviere()`). Glace, sol meuble et courant ne s'appliquent PAS à une poussée : ils règlent une
     * MARCHE (un dé de déplacement, une glissière, un budget). Écart nommé dans `docs/regles/carte-donjon.md`.
     *
     * @param  array{x: int, y: int}  $depart
     * @return array{vers: array{x: int, y: int}, pieges: list<array<string, mixed>>, degats: int, jets: list<array<string, mixed>>}
     */
    private function pousserDuVent(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $depart, string $direction, int $cases): array
    {
        $grille = $this->deplacement->grille($quete, $personnage);
        $poussee = app(MoteurVents::class)->poussee($grille, (int) $depart['x'], (int) $depart['y'], $direction, $cases);

        if ($poussee === null) {
            return ['vers' => $depart, 'pieges' => [], 'degats' => 0, 'jets' => []];
        }

        // Les pièges de la trajectoire : la règle existante, au pas (`MoteurPieges::controlerChemin()`).
        $controle = $this->pieges->controlerChemin($groupe, $quete->carte, $personnage, $etat, $poussee['pas'], $depart);
        $arret = $controle['arret'] ?? null;

        $parcouru = $poussee['pas'];
        $vers = $poussee['fin'];

        if ($arret !== null) {
            $index = null;
            foreach ($parcouru as $i => $case) {
                if ((int) $case['x'] === (int) $arret['x'] && (int) $case['y'] === (int) $arret['y']) {
                    $index = $i;
                    break;
                }
            }
            $parcouru = $index === null ? $parcouru : array_slice($parcouru, 0, $index + 1);
            $vers = ['x' => (int) $arret['x'], 'y' => (int) $arret['y']];
        }

        if (($controle['attente_ecart'] ?? null) !== null) {
            $etat->update(['piege_a_ecarter' => $controle['attente_ecart']]);
        }

        // Rivière, brasier : la même lecture que la marche (un jet par case, un crâne fait mal).
        ['degats' => $degatsTerrain, 'jets' => $jets] = $this->saignerSurRiviere($quete, $parcouru, $personnage);
        $retenus = 0;

        if ($degatsTerrain > 0) {
            $nomTerrain = (string) ($jets[array_key_first(array_filter($jets, fn (array $j) => $j['degats'] > 0))]['terrain'] ?? 'Terrain');
            $retenus = $this->degats->infligerAHeros($personnage, $degatsTerrain, self::SOURCE_DEGATS_TERRAIN, ['terrain' => $nomTerrain]);
        }

        $etat->update(['position_x' => $vers['x'], 'position_y' => $vers['y']]);

        if ($retenus > 0 && (int) $personnage->fresh()->pv_body === 0) {
            $etat->update(['tombe' => true]);
        }

        return ['vers' => $vers, 'pieges' => (array) ($controle['declenchements'] ?? []), 'degats' => $retenus, 'jets' => $jets];
    }

    /**
     * LE CHOIX DU HÉROS après un bouclier (VENTS DE COULOIR, lot H des restes) : l'option `pousser_vent` du menu forcé. La
     * direction est revalidée deux fois — contre la liste BLANCHE décidée au dé (`etat.vent_choix`) et contre la géométrie
     * de maintenant : une case occupée entre-temps n'est jamais une poussée.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudrePousserVent(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $parametres, array $acteur): array
    {
        $vent = (array) $etat->vent_choix;

        if ($vent === []) {
            throw ValidationException::withMessages(['parametres' => 'Aucun vent ne te pousse en ce moment.']);
        }

        $direction = (string) ($parametres['direction'] ?? '');
        $cases = (int) ($vent['cases'] ?? 0);

        if (! in_array($direction, (array) ($vent['directions'] ?? []), true)
            || ! in_array($direction, app(MoteurVents::class)->directions($this->deplacement->grille($quete, $personnage), (int) $vent['x'], (int) $vent['y'], $cases), true)) {
            throw ValidationException::withMessages(['parametres' => 'Cette direction ne fait pas partie de celles où le vent peut te pousser.']);
        }

        $depart = ['x' => (int) $vent['x'], 'y' => (int) $vent['y']];
        $etat->update(['vent_choix' => null]);

        $poussee = $this->pousserDuVent($groupe, $quete, $personnage, $etat, $depart, $direction, $cases);

        $payload = [
            'type' => 'pousser_vent',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'direction' => $direction,
            'cases' => $cases,
            'depart' => $depart,
            'vers' => $poussee['vers'],
            'pieges_declenches' => $poussee['pieges'],
            'degats' => $poussee['degats'],
            'terrain_jets' => $poussee['jets'],
        ];

        Journal::ajouter($groupe, 'jet', $payload, $acteur);

        return $payload;
    }

    /**
     * Lancer un sort CONNU et DISPONIBLE (doc 02 §4-5) : résolution par type
     * (degats / mental / utilitaire), puis le sort est ÉPUISÉ pour la quête
     * (pivot personnage_sorts.disponible = false). Aucune adjacence requise :
     * les sorts se lancent à distance.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSort(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        // La sous-option choisie DEVIENT l'option : même forme de `parametres`,
        // donc ciblage, ligne de vue et mode porte inchangés en aval.
        $option['parametres'] = $this->entreeChoisie($option, $parametres, 'sorts');

        $sort = $this->sortDeLOption($option);

        $connu = $personnage->sorts()->whereKey($sort->id)->first();

        if ($connu === null || ! $connu->pivot->disponible) {
            throw ValidationException::withMessages([
                'option_id' => 'Sort inconnu ou épuisé : chaque sort est lançable une fois par quête (S5).',
            ]);
        }

        // UN MÊME SORT JAMAIS DEUX FOIS DANS LE MÊME TOUR (2026-11-05) : la règle commune de `MoteurSorts::lanceCeTour()`.
        if (MoteurSorts::lanceCeTour($etat, (int) $sort->id)) {
            throw ValidationException::withMessages([
                'option_id' => "{$sort->nom} a déjà été lancé ce tour : un même sort ne se lance pas deux fois dans le même tour.",
            ]);
        }

        $payload = [
            'type' => 'sort',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'sort' => ['id' => $sort->id, 'nom' => $sort->nom, 'element' => $sort->element, 'type' => $sort->type],
            ...$this->lancerSort($quete, $personnage, $etat, $sort, $option, $parametres),
        ];

        // Économie de sorts : un talent (le sort qui abat un monstre) ou l'Anneau
        // de Sort (le sort déclaré au premier tour) peuvent épargner le sort qu'on
        // vient de lancer. Le talent passe d'abord : un effet gratuit ne doit pas
        // dépenser le second lancer de l'anneau.
        $preserve = $this->preserverSort($personnage, $etat, $payload);

        if (! $preserve) {
            $personnage->sorts()->updateExistingPivot($sort->id, ['disponible' => false]);
        }

        MoteurSorts::marquerLanceCeTour($etat, (int) $sort->id);

        Journal::ajouter($groupe, $sort->type === 'degats' ? 'combat' : 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * LE PORTEUR LANCE UN SORT DE DREAD sur les monstres (Talisman du Savoir maudit, Prophecy of Telor p. 10 : « The
     * bearer of the talisman knows two Dread spells … Each time the hero casts one of these spells, they gain 1 Mind
     * Point. Each spell may only be cast once per quest. »).
     *
     * L'effet est LU AU CATALOGUE (`SortDread::effet`), jamais recopié. Rayon : la couture du rayon du héros
     * (`projeterRayon()`), avec l'immunité aux sorts de Dread en plus. Salle : le calcul de dégâts DU MJ
     * (`MoteurDread::degatsInfliges()`, un jet par figure, sa résistance du catalogue) puis la même pose de dégâts sur
     * un monstre (`infligerAMonstre()`). Cible : la liste blanche de `SortsDreadPorteur::entrees()`, revalidée ici.
     *
     * Compteur par quête (`capacites_utilisees`, durable) ; +1 PV de Mind à chaque lancer, plafonné au maximum du
     * porteur (un gain se borne : « gain 1 Mind Point » ne dépasse jamais le maximum).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSortDreadPorteur(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $entree = $this->entreeChoisie($option, $parametres, 'sorts');
        $nom = (string) $entree['nom'];
        $sort = SortDread::where('nom', $nom)->firstOrFail();
        $porteur = app(SortsDreadPorteur::class);
        $zone = (string) data_get($sort->effet, 'zone');
        $immune = static fn (InstanceMonstre $m): bool => $m->monstre->immuniseAuxSorts();

        if ($zone === MotsClesSortDread::ZONE_RAYON) {
            $cibleId = (int) ($parametres['cible_id'] ?? 0);

            if (! collect((array) ($entree['cibles'] ?? []))->contains('instance_id', $cibleId)) {
                throw ValidationException::withMessages(['cible_id' => 'Cible illégale : ce sort ne vise pas cette figure.']);
            }

            $cible = $quete->instancesMonstres()->with('monstre')->whereKey($cibleId)->firstOrFail();
            $direction = $porteur->directionVers($quete, $etat, $cible);

            if ($direction === null) {
                throw ValidationException::withMessages(['cible_id' => 'Cible illégale : aucun rayon ne l\'atteint.']);
            }

            $touches = $this->projeterRayon(
                $groupe, $quete, $etat, $personnage, $direction,
                (int) data_get($sort->effet, 'degats_fixes', 0), false, $nom, false, null, $immune,
            );
        } elseif ($zone === MotsClesSortDread::ZONE_SALLE) {
            if ($porteur->cibles($quete, $etat, $sort) === null) {
                throw ValidationException::withMessages(['cible_id' => 'Aucune figure dans cette salle : ce sort n\'a rien à frapper.']);
            }

            $salles = (array) ($quete->carte?->grille['salles'] ?? []);
            $salle = Salles::indexDe($salles, (int) $etat->position_x, (int) $etat->position_y);
            $touches = [];

            foreach ($porteur->figuresAtteignables($quete) as $figure) {
                if (Salles::indexDe($salles, (int) $figure->position_x, (int) $figure->position_y) !== $salle) {
                    continue;
                }

                // Le calcul de dégâts du MJ, le seul qui fasse foi pour un sort de Dread : jet de résistance par figure.
                $degats = (int) app(MoteurDread::class)->degatsInfliges($sort, $quete, $figure, null, (int) $figure->pv_body)['degats'];

                // UNIQUE point de passage de la mort d'un monstre (un monstre à PHASES y adopte la forme suivante).
                $resultatMort = $this->degats->infligerAMonstre(
                    $figure, $degats, MoteurDegats::SOURCE_SORT_HEROS, ['sort' => $nom], $personnage,
                );

                $touches[] = [
                    'type' => 'monstre',
                    'instance_id' => $figure->id,
                    'nom' => $figure->nomAffiche(),
                    'degats' => $degats,
                    'vaincu' => $resultatMort['vaincu'],
                    'changement_phase' => $resultatMort['changement_phase'],
                    'reaction_monstre' => $resultatMort['reaction'],
                    'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
                ];
            }
        } else {
            throw ValidationException::withMessages(['option_id' => 'Zone de ce sort non prise en charge.']);
        }

        // +1 PV de Mind à chaque lancer (« Each time the hero casts one of these spells, they gain 1 Mind Point »). Mode RPG :
        // plafonné au maximum du porteur. Mode CLASSIQUE (lot E2, René, 2026-11-26 : « dépasse le maximum ») : le TOTAL
        // monte, d'une quête à l'autre, jusqu'à l'arène de la q. 10 (`Classique\TalismanDeTelor::esprit()`).
        $mindAvant = (int) $personnage->pv_mind;
        if ($quete->estConstruite()) {
            app(\App\Partie\Classique\TalismanDeTelor::class)->esprit($personnage, 1);
        } else {
            $personnage->pv_mind = min((int) $personnage->pv_mind_max, $mindAvant + 1);
            $personnage->save();
        }

        // Une fois par quête et par sort : le compteur vit dans l'état de quête (durable), il meurt avec la quête.
        app(Talents::class)->marquerUtilisee($etat, SortsDreadPorteur::COMPTEUR.$nom);

        $payload = [
            'type' => 'sort_dread_porteur',
            'option_id' => $option['id'],
            'sort' => $nom,
            'zone' => $zone,
            'personnage' => (string) $personnage->nom,
            'personnage_id' => (int) $personnage->id,
            'touches' => $touches,
            'mind_gagne' => (int) $personnage->pv_mind - $mindAvant,
            'pv_mind' => (int) $personnage->pv_mind,
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * LE MJ LANCE UN SORT DE HÉROS à la place du héros dont il a la main (*Dominate*, F9528 p. 10 : « Zargon
     * may move, fight, cast spells […] as the Dominated hero (including attacking other heroes) »).
     *
     * Appelée par {@see HerosJoueParLeMj}, hors de la requête d'un héros — pendant la phase du Sorcier. La
     * résolution est celle d'un sort lancé par son joueur, au mot près : `lancerSort()` (ligne de vue,
     * garde-fous de ciblage, couture de réaction du MJ, effet par type) sur une cible HÉROS — c'est la branche
     * « tir ami » de `sortDegats()`, qui existe depuis le début (doc 02 §5, S3) —, puis le sort est ÉPUISÉ
     * (« chaque sort est lançable une fois par quête ») : Zargon dépense réellement ce qui appartient au héros.
     *
     * L'option reconstruite porte exactement ce que le menu aurait porté — `sort_id` et UNE cible légale :
     * le héros visé, que la couture a déjà choisi en ligne de vue. Un refus du résolveur (ligne de vue plus
     * stricte, sort sans prise) remonte en `ValidationException` : l'appelant retombe sur la marche et le coup.
     *
     * @return array<string, mixed>
     */
    public function lancerSortSousControleMj(
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        Sort $sort,
        Personnage $victime,
    ): array {
        $option = [
            'id' => 'domination_sort',
            'type' => 'sort',
            'parametres' => [
                'sort_id' => $sort->id,
                'cibles' => [['type' => 'heros', 'id' => (int) $victime->id, 'nom' => $victime->nom]],
            ],
        ];
        $parametres = ['cible_id' => (int) $victime->id, 'cible_type' => 'heros'];

        $resultat = $this->lancerSort($quete, $personnage, $etat, $sort, $option, $parametres);

        $personnage->sorts()->updateExistingPivot($sort->id, ['disponible' => false]);

        // Même forme que le payload de `resoudreSort()` : le fil et la table le lisent par leurs arms de `sort`.
        return [
            'type' => 'sort',
            'option_id' => 'domination_sort',
            'libelle' => null,
            'sort' => ['id' => $sort->id, 'nom' => $sort->nom, 'element' => $sort->element, 'type' => $sort->type],
            ...$resultat,
        ];
    }

    /**
     * Utiliser un parchemin du sac (doc 02 §6, S1/S4) : lanceur (magicien /
     * elfe) → réussite automatique ; non-lanceur → jet de Mind à la
     * difficulté du sort (1-3). CONSOMMÉ dans tous les cas — échec =
     * gaspillé. La résolution de l'effet est celle du sort (sans toucher au
     * répertoire du héros).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreParchemin(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        // Même substitution que pour les sorts : l'entrée choisie devient
        // l'option, et `inventaire_id` retrouve la place qu'il avait.
        $option['parametres'] = $this->entreeChoisie($option, $parametres, 'parchemins');

        $ligne = $personnage->inventaire()
            ->with('objet')
            ->whereKey((int) data_get($option, 'parametres.inventaire_id', 0))
            ->first();

        $sort = $ligne === null ? null : Sort::find(data_get($ligne->objet?->effet, 'sort_id'));

        if ($sort === null) {
            throw ValidationException::withMessages(['option_id' => 'Parchemin introuvable dans le sac de ce héros.']);
        }

        $difficulteLecture = MoteurSorts::difficulteLecture($personnage, $sort);
        $estLanceur = $difficulteLecture === null;

        $payload = [
            'type' => 'parchemin',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'sort' => ['id' => $sort->id, 'nom' => $sort->nom, 'element' => $sort->element, 'type' => $sort->type],
            'lanceur_de_sorts' => $estLanceur,
        ];

        $reussi = true;

        if (! $estLanceur) {
            $difficulte = $difficulteLecture;
            $jet = (new JetCompetence($this->des))->resoudre((int) $personnage->attribut_mind, $difficulte);
            $reussi = $jet->estReussi();

            $payload['jet'] = [
                'attribut' => 'mind',
                'difficulte' => $difficulte,
                'des_lances' => (int) $personnage->attribut_mind,
                'succes' => $jet->succes,
                'issue' => $jet->issue->value,
                'faces' => array_map(fn ($face) => $face->value, $jet->faces),
            ];
        }

        if ($reussi) {
            $payload += $this->lancerSort($quete, $personnage, $etat, $sort, $option, $parametres);
        }

        // Consommé dans TOUS les cas (S1) — échec = parchemin gaspillé. Un seul
        // point de passage pour cette règle : la relance de Vision du futur s'en sert aussi.
        // ⚠ Journalisé AVANT : un parchemin à plusieurs usages qui s'effrite à sa dernière
        // lecture écrit « … est épuisé et se brise » (`MoteurCharges`) — après la lecture,
        // pas avant (2026-10-29).
        $payload['consomme'] = true;
        $payload['gaspille'] = ! $reussi;

        Journal::ajouter($groupe, $reussi && $sort->type === 'degats' ? 'combat' : 'action', $payload, $acteur);

        $this->sorts->consommerParchemin($ligne);

        return $payload;
    }

    /**
     * « Se concentrer » (S6, nœud magicien) : sacrifie le tour (a_joue est
     * marqué par l'appelant) pour rendre disponible UN sort épuisé au choix
     * (parametres.sort_id) — une seule fois par quête, comptée dans
     * `etat_personnage_quete.capacites_utilisees` comme toute capacité de
     * cette fréquence (elle vivait en cache jusqu'au 2026-09-02).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreConcentration(
        Groupe $groupe,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        if (! $this->sorts->concentrationDisponible($personnage, $etat)) {
            throw ValidationException::withMessages([
                'option_id' => 'Concentration indisponible : nœud magicien requis, une seule fois par quête (S6).',
            ]);
        }

        // ⚠ Liste blanche PORTÉE PAR L'OPTION, comme partout ailleurs. Ce
        // chemin validait contre la base : sûr par accident (le répertoire est
        // un sur-ensemble légitime), mais ce n'était pas le patron, et il
        // divergeait de la feuille qui, elle, envoie une `cle`.
        $entree = $this->entreeChoisie($option, $parametres, 'sorts');
        $sort = $personnage->sorts()->whereKey((int) ($entree['sort_id'] ?? 0))->first();

        if ($sort === null || $sort->pivot->disponible) {
            throw ValidationException::withMessages([
                'parametres' => 'Choisissez un sort ÉPUISÉ à récupérer.',
            ]);
        }

        $personnage->sorts()->updateExistingPivot($sort->id, ['disponible' => true]);
        $this->sorts->marquerConcentrationUtilisee($personnage, $etat);

        $payload = [
            'type' => 'concentration',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'sort_recupere' => ['id' => $sort->id, 'nom' => $sort->nom],
            'tour_sacrifie' => true,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * TUNNELIER (nain·Mine, pouvoir final, lot B, 2026-10-23) : une fois par quête, le héros reçoit pour CE tour
     * l'effet exact du sort Traverser la Pierre, et le paie au même coût : l'ACTION (créneau `action`, celui de
     * tout sort — `creneauOption()` n'y déroge pas). `MoteurSorts::appliquerTunnelier()` pose le buff du sort.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreTunnelier(
        Groupe $groupe,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        if (! $this->sorts->tunnelierDisponible($personnage, $etat)) {
            throw ValidationException::withMessages([
                'option_id' => 'Tunnelier indisponible : une fois par quête, au nœud nain.',
            ]);
        }

        $this->sorts->appliquerTunnelier($personnage, $etat);

        $payload = [
            'type' => 'tunnelier',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'personnage' => $personnage->nom,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * MÉMOIRE PARFAITE (magicien·Érudition, pouvoir final, lot B, 2026-10-23) : récupère un sort épuisé comme
     * « Se concentrer », mais SANS sacrifier le tour ni l'action — un geste libre. Fenêtre propre (son nom), une
     * fois par quête. La liste est celle que l'option porte (`parametres.sorts`) ; elle est revalidée ici.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreMemoireParfaite(
        Groupe $groupe,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        if (! $this->sorts->memoireDisponible($personnage, $etat)) {
            throw ValidationException::withMessages([
                'option_id' => 'Mémoire parfaite indisponible : une fois par quête, au nœud magicien.',
            ]);
        }

        $entree = $this->entreeChoisie($option, $parametres, 'sorts');
        $sort = $personnage->sorts()->whereKey((int) ($entree['sort_id'] ?? 0))->first();

        if ($sort === null || $sort->pivot->disponible) {
            throw ValidationException::withMessages([
                'parametres' => 'Choisissez un sort ÉPUISÉ à récupérer.',
            ]);
        }

        $personnage->sorts()->updateExistingPivot($sort->id, ['disponible' => true]);
        $this->sorts->marquerMemoireUtilisee($personnage, $etat);

        // Le payload de la Concentration, drapeau à l'appui : le fil dit « geste libre », jamais « tour sacrifié ».
        $payload = [
            'type' => 'concentration',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'sort_recupere' => ['id' => $sort->id, 'nom' => $sort->nom],
            'geste_libre' => true,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * `sacrifice_pv_pour_sort` (Prix du pacte, warlock) : 1 PV de Body contre un
     * sort épuisé rendu relançable.
     *
     * Coûte le créneau d'ACTION, pas le tour entier — c'est ce qui le distingue
     * de « Se concentrer », qui sacrifie le tour : l'un paie en temps, l'autre
     * en sang, et payer les deux ne laisserait personne le choisir.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSacrificePourSort(
        Groupe $groupe,
        Personnage $personnage,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        // ⚠ Liste blanche PORTÉE PAR L'OPTION, comme partout ailleurs. Ce
        // chemin validait contre la base : sûr par accident (le répertoire est
        // un sur-ensemble légitime), mais ce n'était pas le patron, et il
        // divergeait de la feuille qui, elle, envoie une `cle`.
        $entree = $this->entreeChoisie($option, $parametres, 'sorts');
        $sort = $personnage->sorts()->whereKey((int) ($entree['sort_id'] ?? 0))->first();

        if ($sort === null || $sort->pivot->disponible) {
            throw ValidationException::withMessages([
                'parametres' => 'Choisissez un sort ÉPUISÉ à récupérer.',
            ]);
        }

        if (! $this->sorts->sacrifierPourUnSort($personnage, $sort)) {
            throw ValidationException::withMessages([
                'option_id' => 'Pacte impossible : talent requis, et il faut plus d\'1 PV de Body à dépenser.',
            ]);
        }

        $personnage->refresh();

        $payload = [
            'type' => 'sacrifice_sort',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'sort_recupere' => ['id' => $sort->id, 'nom' => $sort->nom],
            'pv_body_paye' => 1,
            'pv_body_apres' => (int) $personnage->pv_body,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * DÉTRUIRE LES ENTRAVES — *Étreinte des Ronces* (carte *Creeping Grasp*) :
     * « The targeted hero or another adjacent hero can spend AN ACTION to
     * destroy the vines, freeing the ensnared hero. »
     *
     * ⚠ C'est le premier — et le seul — lecteur du `fin: liberation` que la
     * condition *Immobilisé* porte au catalogue depuis la création de la table.
     * Sans lui, la carte poserait une entrave que rien au monde ne lèverait :
     * la condition n'a pas de compteur (`duree_defaut: 0`), et c'était bien
     * l'intention — l'action EST la sortie.
     *
     * ⚠ `parametres.cible_id` est validé contre la liste publiée par le menu.
     * Sans ce contrôle, un client libérerait un compagnon à l'autre bout du
     * donjon — la règle de la liste blanche, la même qu'ailleurs.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreLiberationEntraves(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $cibleId = (int) ($parametres['cible_id'] ?? $personnage->id);
        $legales = array_map('intval', array_column((array) ($option['parametres']['cibles'] ?? []), 'id'));

        if (! in_array($cibleId, $legales, true)) {
            throw ValidationException::withMessages([
                'parametres' => 'Cible hors de portée : choisissez un héros entravé à votre contact.',
            ]);
        }

        $cible = $quete->etatsPersonnages()->where('personnage_id', $cibleId)->with('personnage')->firstOrFail();
        $libere = $cible->personnage;

        // Toutes les conditions qui interdisent le déplacement tombent, pas
        // seulement « Immobilisé » : c'est la MÉCANIQUE qui est visée, comme
        // partout ailleurs dans ce moteur depuis le recâblage des talents. Une
        // seconde carte d'entrave n'aura rien à recâbler.
        // (`entravesLiberables()` : le grésil et les liens à PV ne se lèvent pas
        // d'une action gratuite — l'un expire, les autres s'attaquent.)
        foreach ($this->sorts->entravesLiberables($libere) as $condition) {
            $this->dread->retirerConditionHeros($libere, (string) $condition->nom);
        }

        // LIANES AGRIPPANTES (Jungles of Delthrak p. 4) : « they or another
        // adjacent hero spends an action to destroy the vines. The hero is then
        // freed and the trap is removed from the board. » C'est LA MÊME action
        // que celle d'*Étreinte des Ronces* (même condition `Immobilisé`, mêmes
        // mots) : une seule option, un seul résolveur — celui-ci retire en plus
        // le PIÈGE qui tenait le héros, s'il y en avait un.
        $lianes = $quete->carte === null ? [] : $this->pieges->libererLianes($quete->carte, (int) $libere->id);

        $payload = [
            'type' => 'liberer_entraves',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'cible' => ['personnage_id' => $libere->id, 'nom' => $libere->nom],
            'sur_soi' => $libere->id === $personnage->id,
            'lianes_detruites' => $lianes,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * ATTAQUER LES LIENS — *Strands of Binding* (High Mage) : « They entangle one
     * target who may not move or attack until the tendrils are destroyed. Tendrils
     * have 1 Body Point and roll 4 Defend dice. »
     *
     * Le héros ligoté OU un voisin au contact lance ses dés d'attaque contre 4 dés
     * de défense (boucliers blancs, comme un mur magique) ; un seul dégât suffit.
     * ⚠ Le héros ligoté peut lui-même trancher ses liens : la carte lui interdit
     * d'attaquer un ENNEMI, pas de se défaire de ses propres liens — l'inverse
     * figerait un groupe réduit à un seul héros ligoté, sans sortie.
     * La cible est validée contre la liste blanche du menu (`parametres.cibles`).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreAttaqueLiens(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $cibleId = (int) ($parametres['cible_id'] ?? $personnage->id);
        $legales = array_map('intval', array_column((array) ($option['parametres']['cibles'] ?? []), 'id'));

        if (! in_array($cibleId, $legales, true)) {
            throw ValidationException::withMessages([
                'parametres' => 'Cible hors de portée : choisissez un héros ligoté à votre contact.',
            ]);
        }

        $ligote = $quete->etatsPersonnages()->where('personnage_id', $cibleId)->with('personnage')->firstOrFail()->personnage;
        $liens = $this->sorts->liensDe($ligote);

        if ($liens === null) {
            throw ValidationException::withMessages(['parametres' => 'Ce héros n\'est plus ligoté.']);
        }

        $desDefense = (int) data_get($liens->effet, 'liens_defense', 0);
        $desAttaque = $personnage->estEnChoc() ? 1 : max(0, (int) $personnage->des_attaque);

        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: $desAttaque,
            desDefense: $desDefense,
            typeDefenseur: TypeFigurine::Heros,
            pvBodyDefenseur: 1,
        );

        $detruit = $resultat->degats > 0;

        if ($detruit) {
            $this->dread->retirerConditionHeros($ligote, (string) $liens->nom);
        }

        // Même forme que `attaque_mobilier` : la table et le fil du combat savent
        // déjà dessiner « une pièce de décor qu'on frappe ».
        $payload = [
            'type' => 'attaque_mobilier',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'mobilier' => "Liens magiques de {$ligote->nom}",
            'des_attaque' => $desAttaque,
            'des_defense' => $desDefense,
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $resultat->degats,
            'pv_body_avant' => 1,
            'pv_body_apres' => $detruit ? 0 : 1,
            'detruit' => $detruit,
            ...$resultat->pourJournal(),
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * `soin_allie` (Ballade apaisante du barde, Appel au ralliement du
     * chevalier) : rend 1d6 PV de Body à un héros AU CONTACT, une fois par
     * quête.
     *
     * ⚠ Sur un héros TOMBÉ, le soin le remet debout — c'est le seul intérêt de
     * courir jusqu'à lui, et un soin qui laisserait le compagnon à terre à 3 PV
     * ne serait jamais joué.
     *
     * ⚠ `parametres.cible_id` est validé contre la liste publiée par le menu
     * (`option.parametres.cibles`) et non contre la quête entière : l'option ne
     * porte plus la légalité de sa cible depuis le ciblage en deux temps, et
     * sans ce contrôle un client soignerait à travers tout le donjon.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSoinAllie(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        if (! $this->talents->disponible($personnage, $etat, 'soin_allie')) {
            throw ValidationException::withMessages([
                'option_id' => 'Soin indisponible : talent requis, une seule fois par quête.',
            ]);
        }

        $cibleId = (int) ($parametres['cible_id'] ?? 0);
        $legales = array_map('intval', array_column((array) ($option['parametres']['cibles'] ?? []), 'id'));

        if (! in_array($cibleId, $legales, true)) {
            throw ValidationException::withMessages([
                'parametres' => 'Cible hors de portée : choisissez un héros à votre contact.',
            ]);
        }

        $cible = $quete->etatsPersonnages()->where('personnage_id', $cibleId)->with('personnage')->firstOrFail();
        $soigne = $cible->personnage;

        $avant = (int) $soigne->pv_body;
        $de = $this->des->d6();
        $soigne->update(['pv_body' => min((int) $soigne->pv_body_max, $avant + $de)]);
        $rendus = (int) $soigne->pv_body - $avant;

        // Un héros à terre se relève dès qu'il repasse au-dessus de zéro.
        if ($cible->tombe && (int) $soigne->pv_body > 0) {
            $cible->update(['tombe' => false]);
        }

        $this->talents->consommer($personnage, $etat, 'soin_allie');

        $payload = [
            'type' => 'soin_allie',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'de' => $de,
            'soin_pv_body' => $rendus,
            'cible' => ['personnage_id' => $soigne->id, 'nom' => $soigne->nom],
            'pv_body_apres' => (int) $soigne->pv_body,
            'releve' => (int) $soigne->pv_body > 0 && $rendus > 0,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * `saute_tour_monstre` — HURLEMENT (barbare, portée `contact`) et MOT DE POUVOIR (barde, portée `vue`), lot A
     * (2026-10-23) : le monstre perd son prochain tour, par la condition `saute_tour` de Tempête, SANS jet. Une
     * action, une fois par quête.
     *
     * ⚠ La liste des cibles est lue dans `SauteTourMonstre` (point de passage unique, menu compris). `contact`
     * n'a rien à choisir ; `vue` porte la liste blanche que `parametres.cible_id` doit honorer, et que l'on
     * revalide ici, au moment de frapper : le monstre doit toujours être vu.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreSauteTourMonstre(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $portee = (string) ($option['parametres']['portee'] ?? '');
        $criteres = ['cible' => $portee];

        if (! in_array($portee, ['contact', 'vue'], true)
            || ! $this->talents->disponible($personnage, $etat, 'saute_tour_monstre', $criteres)) {
            throw ValidationException::withMessages([
                'option_id' => 'Action indisponible : talent requis, une seule fois par quête.',
            ]);
        }

        if ($portee === 'contact') {
            $cibles = $this->sauteTour->auContact($quete, $etat);
        } else {
            $cibleId = (int) ($parametres['cible_id'] ?? 0);
            $legales = array_map('intval', array_column((array) ($option['parametres']['cibles'] ?? []), 'id'));

            if (! in_array($cibleId, $legales, true)) {
                throw ValidationException::withMessages([
                    'parametres' => 'Cible hors de vue : choisissez un monstre que tu vois.',
                ]);
            }

            $cibles = $this->sauteTour->vus($quete, $etat, $personnage)
                ->filter(fn (InstanceMonstre $instance): bool => (int) $instance->id === $cibleId)
                ->values();
        }

        if ($cibles->isEmpty()) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucun monstre à faire passer son tour ici.',
            ]);
        }

        foreach ($cibles as $instance) {
            $this->sauteTour->poser($instance);
        }

        $noeud = $this->talents->noeud($personnage, 'saute_tour_monstre', $criteres);
        $this->talents->consommer($personnage, $etat, 'saute_tour_monstre', $criteres);

        $payload = [
            'type' => 'saute_tour_monstre',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'capacite' => $noeud?->nom,
            'portee' => $portee,
            'cibles' => $cibles
                ->map(fn (InstanceMonstre $instance): array => ['instance_id' => (int) $instance->id, 'nom' => $instance->nomAffiche()])
                ->values()
                ->all(),
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * `tir_traversant` — FLÈCHE TRAVERSANTE (elfe, Œil), lot A (2026-10-23) : un tir à l'arme à distance dans UNE
     * direction, qui frappe CHAQUE ennemi de la ligne (géométrie de `Rayon`, celle du menu). Chaque ennemi se défend
     * séparément, aux dés de l'arme (`frapper()`, tir à distance). Une action, une fois par quête.
     *
     * ⚠ Annoncé AVANT les frappes, comme la frappe balayée : le fil dit d'où viennent les lignes de jet qui suivent.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreTirTraversant(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $direction = (string) ($option['parametres']['direction'] ?? '');

        if (! isset(Rayon::DIRECTIONS[$direction])) {
            throw ValidationException::withMessages(['option_id' => 'Direction de tir inconnue.']);
        }

        if (! $this->talents->disponible($personnage, $etat, 'tir_traversant')) {
            throw ValidationException::withMessages([
                'option_id' => 'Flèche traversante indisponible : talent requis, une seule fois par quête.',
            ]);
        }

        $arme = $this->equipement->armeDistanceEnMain($personnage);

        if ($arme === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Flèche traversante : il te faut une arme à distance en main.',
            ]);
        }

        $cibles = $this->tirTraversant->cibles($quete, $etat, $direction, $arme);

        if ($cibles->isEmpty()) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucun ennemi sur cette ligne : rien à traverser.',
            ]);
        }

        $noeud = $this->talents->noeud($personnage, 'tir_traversant');
        $this->talents->consommer($personnage, $etat, 'tir_traversant');

        $payload = [
            'type' => 'tir_traversant',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'capacite' => $noeud?->nom ?? 'Flèche traversante',
            'direction' => $direction,
            'cibles' => $cibles->count(),
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        $frappes = [];

        foreach ($cibles as $instance) {
            $frappes[] = $this->frapper(
                $groupe, $quete, $etat, $personnage, $instance,
                tirADistance: true,
                ligneArme: $arme,
                meta: [
                    'option_id' => $option['id'],
                    'libelle' => $payload['capacite'],
                    'traversant' => true,
                ],
                acteur: $acteur,
            );
        }

        $payload['frappes'] = $frappes;
        $payload['vaincus'] = count(array_filter($frappes, static fn (array $frappe): bool => ! empty($frappe['cible_vaincue'])));

        return $payload;
    }

    /**
     * Résolution de l'EFFET d'un sort (commune au sort connu et au
     * parchemin) — par type de catalogue.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function lancerSort(
        Quete $quete,
        Personnage $lanceur,
        EtatPersonnageQuete $etat,
        Sort $sort,
        array $option,
        array $parametres,
    ): array {
        // DÉGUISEMENT (mode classique, lot K6) : « Refrain from casting spells » — tout sort lancé le fait perdre.
        if ($quete->groupe !== null) {
            app(\App\Partie\Classique\Deguisement::class)->surSort($quete->groupe, $etat, $lanceur);
        }

        // Second mode (Génie : « ouvre une porte au choix OU attaque ») — traité
        // AVANT tout garde-fou de ciblage, parce qu'il ne vise pas une figure
        // mais une PORTE. Placé plus bas, il n'était jamais atteint : le
        // contrôle de ligne de vue ci-dessous appelle `cibleSort()`, qui exigeait
        // un `cible_id` que ce mode ne porte pas — chaque tentative d'ouverture à
        // distance échouait donc sur « Cible requise : parametres.cible_id »
        // (constaté en partie réelle, 2026-08-06).
        if (data_get($option, 'parametres.mode') === 'ouvre_porte') {
            return $this->sortOuvrePorte($quete, $sort, $option);
        }

        // MUR MAGIQUE (Wall of Stone, 2026-10-06) : la case est le choix, pas
        // une figure — même raison exacte que le mode `ouvre_porte` juste
        // au-dessus, traité AVANT tout garde-fou de ciblage qui exigerait un
        // `cible_id`.
        if (data_get($option, 'parametres.mode') === 'pose_mur_magique') {
            return $this->poserMurMagiqueSort($quete, $sort, $option);
        }

        // PONT DE GLACE (*Ice Bridge*, lot 4, 2026-11-13) : l'élément couvert est le choix — même raison que le mur, traité
        // AVANT tout garde-fou de ciblage (un pont ne vise aucune figure).
        if (data_get($option, 'parametres.mode') === 'pose_pont') {
            return $this->poserPontSort($quete, $lanceur, $etat, $sort, $option);
        }

        // VOILE D'OMBRE (Cloak of Shadows, Spells of Darkness, 2026-10-08) :
        // l'emplacement est le choix — même raison que le mur. L'état du lanceur
        // est relu ICI (jamais pris au menu) : `MoteurOmbre::poser()` revérifie
        // l'emplacement contre sa position COURANTE.
        if (data_get($option, 'parametres.mode') === 'pose_ombre') {
            return app(MoteurOmbre::class)->poser(
                $quete, $lanceur, $etat, array_values((array) data_get($option, 'parametres.cases', [])),
            );
        }

        // CLAIRVOYANCE (Spells of Detection, 2026-10-06) : la salle est le choix,
        // et ne vise aucune figure — même raison que le mur ci-dessus.
        if (data_get($option, 'parametres.mode') === 'vision_salle') {
            return $this->visionSalleSort($quete, $sort, $option);
        }

        // UNLEARN (Spells of Protection, 2026-10-08) : la cible perd UN sort tiré
        // au hasard, pour toute la quête. Cible monstre (Sorcier) ou héros —
        // `cibleSort()` la valide contre la liste du menu, comme tout sort.
        if (! empty($sort->effet['oublie_sort'])) {
            return $this->sousReactionMj(
                $quete, $lanceur, $etat, $sort, $option, $parametres, cibleUnique: true,
                effet: fn (array $o, array $p) => $this->oublierSortSort($quete, $sort, $o, $p),
            );
        }

        // ÉCLAIR : même raison, un cran plus loin — il ne vise pas une figure
        // mais une DIRECTION, et le garde-fou ci-dessous réclamerait un
        // `cible_id` qu'il ne porte pas.
        if (! empty(($sort->effet ?? [])[self::EFFET_RAYON])) {
            return $this->sousReactionMj(
                $quete, $lanceur, $etat, $sort, $option, $parametres, cibleUnique: false,
                effet: fn (array $o, array $p) => $this->rayonDeSort($quete, $lanceur, $etat, $sort, $o),
            );
        }

        // Garde-fou de ligne de vue (doc 03 §36) : un sort offensif (degats /
        // mental) exige que la cible soit VISIBLE — une figure interposée coupe
        // la vue. Revérifié ici même si un menu périmé listait la cible.
        // ⚠ Un sort de ZONE (`zone`, Flamme hypnotique) n'a aucune figure à viser :
        // il balaie la salle du lanceur, et le menu ne lui donne donc AUCUNE liste
        // `cibles` (`ciblesLegales()` rend null). Exiger ici un `cible_id` le
        // rendait injouable par la route : « Cible requise » à chaque lancer.
        if (in_array($sort->type, ['degats', 'mental'], true) && data_get($sort->effet, 'zone') === null) {
            $this->verifierLigneDeVueSort($quete, $etat, $option, $parametres);
        }

        // Une ZONE (Flamme hypnotique) balaie tout ce qui se tient dans la salle : aucune
        // figure unique n'est visée — la couture du MJ le sait par `cibleUnique`.
        return $this->sousReactionMj(
            $quete, $lanceur, $etat, $sort, $option, $parametres,
            cibleUnique: data_get($sort->effet, 'zone') === null,
            effet: fn (array $o, array $p) => match ($sort->type) {
                // ZONE DE DÉGÂTS (Morsure du Froid, 2026-11-13) : la zone EST la cible — chaque figure, séparément
                // (`sortDeZoneDegats()`). Une cible unique n'y a pas de sens : `cibleSort()` la réclamerait en vain.
                // L'OPTION (`$o`) porte le carré choisi (`parametres.cases`, sorts de zone carré) : elle est la liste blanche validée.
                'degats' => data_get($sort->effet, 'zone') !== null
                    ? $this->sortDeZoneDegats($quete, $sort, $lanceur, $etat, $o)
                    : $this->sortDegats($quete, $sort, $o, $p, $lanceur),
                'mental' => $this->sortMental($quete, $sort, $o, $p, $lanceur),
                default => $this->sortUtilitaire($quete, $lanceur, $etat, $sort, $o, $p),
            },
        );
    }

    /**
     * LA COUTURE « LE MJ RÉAGIT AU SORT D'UN HÉROS » (René, 2026-10-15) : enveloppe de
     * l'effet d'un sort, appelée par les trois sorties de `lancerSort()` — la seule
     * porte par laquelle un sort de héros, connu ou parchemin, atteint un monstre.
     *
     * Le MOTEUR décide (`ReactionsMj`), jamais le MJ IA, et le héros n'est pas
     * consulté : la résolution est synchrone. Trois issues, annoncées dans la clé
     * `reactions_mj` du payload (contrat : §« Le MJ réagit au sort d'un héros ») :
     *
     *  - `annule` : le sort est lancé — donc épuisé par l'appelant — puis sans effet.
     *    Le payload ne porte que la cible visée, `sort_annule: true`, et la réaction ;
     *  - `renvoie` : l'effet est joué sur le LANCEUR (`viserLeLanceur()`), par la même
     *    méthode d'effet que s'il avait visé le héros d'emblée — « The hero then suffers
     *    the effect of the spell » — et jamais par une seconde copie des règles ;
     *  - `resiste` / aucune : l'effet part, `resiste` en laissant la trace du jet.
     *
     * Puis *Break* (`apresSortDeHeros()`), seule réaction qui se joue APRÈS l'effet.
     *
     * ⚠ Appelée APRÈS la validation de la cible et de la ligne de vue : une réaction ne
     * doit jamais dépenser une carte pour un lancer que la route refuse.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  \Closure(array<string, mixed>, array<string, mixed>): array<string, mixed>  $effet
     *         l'effet du sort, avec l'option et les paramètres à utiliser
     * @return array<string, mixed>
     */
    private function sousReactionMj(
        Quete $quete,
        Personnage $lanceur,
        EtatPersonnageQuete $etat,
        Sort $sort,
        array $option,
        array $parametres,
        bool $cibleUnique,
        \Closure $effet,
    ): array {
        $visees = $this->monstresVisesParSort($quete, $etat, $sort, $option, $parametres);

        // LE MÉTÉORE : un sort qui VISE une figure lui vaut un météore, qu'il soit annulé, renvoyé, résisté ou non
        // (le héros a LANCÉ le sort). Un sort qui ne la vise pas ne déclenche rien (`MoteurMeteore`).
        foreach ($visees as $visee) {
            $this->meteoreDu($visee, $lanceur);
        }

        $decision = $this->reactionsMj->auSortDeHeros($quete, $lanceur, $etat, $visees, $cibleUnique);
        $reactions = $decision === null ? [] : [$decision];
        $premiere = $visees->first();

        if ($decision !== null && $decision['issue'] === ReactionsMj::ISSUE_ANNULE) {
            return [
                ...($cibleUnique && $premiere !== null
                    ? ['cible' => ['type' => 'monstre', 'instance_id' => (int) $premiere->id, 'nom' => $premiere->nomAffiche()]]
                    : []),
                'sort_annule' => true,
                'reactions_mj' => $reactions,
            ];
        }

        if ($decision !== null && $decision['issue'] === ReactionsMj::ISSUE_RENVOIE) {
            [$optionRenvoyee, $parametresRenvoyes] = $this->viserLeLanceur($lanceur, $option, $parametres);

            try {
                $renvoye = $effet($optionRenvoyee, $parametresRenvoyes);
            } catch (ValidationException) {
                // Le sort n'a plus de prise sur son propre lanceur (Désapprentissage :
                // plus aucun sort à lui faire perdre). Il est renvoyé, sans effet.
                $renvoye = [];
            }

            return [...$renvoye, 'sort_renvoye' => true, 'reactions_mj' => $reactions];
        }

        $photo = $this->reactionsMj->photographier($visees);
        $resultat = $effet($option, $parametres);

        foreach ($this->reactionsMj->apresSortDeHeros($photo) as $rupture) {
            $reactions[] = $rupture;

            // LA VÉRITÉ du payload (même leçon que la rupture immédiate de Sommeil) :
            // `effet_applique` dit si la condition est EN VIGUEUR une fois le sort lancé.
            if (array_key_exists('effet_applique', $resultat)) {
                $resultat['effet_applique'] = false;
                $resultat['rompu_par_mj'] = true;
            }
        }

        return $reactions === [] ? $resultat : [...$resultat, 'reactions_mj' => $reactions];
    }

    /**
     * Les MONSTRES qu'un sort de héros prend pour cible — ce que la couture du MJ doit
     * savoir et que seul le résolveur sait lire : une figure choisie (dégâts, mental,
     * Désapprentissage), tout ce qui se tient sur la ligne d'un rayon, ou toute la salle
     * d'un sort de zone. Vide pour un soin, un soutien, une porte, un mur.
     *
     * ⚠ Aucune règle n'est réécrite ici : la figure vient de `cibleSort()` (la même
     * validation que l'effet), le rayon de `casesDuRayon()`/`monstresSur()`, la zone de
     * `monstresDeLaSalleDeCase()` — que `sortDeZone()` lit aussi.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    private function monstresVisesParSort(
        Quete $quete,
        EtatPersonnageQuete $etat,
        Sort $sort,
        array $option,
        array $parametres,
    ): \Illuminate\Support\Collection {
        // ZONE DE DÉGÂTS (Morsure du Froid, 2026-11-13 ; Tempête de Glace, lot 3) : les monstres qu'elle frappe — le MÊME calcul
        // que la résolution (`MoteurSorts::figuresDeZone()`), que le menu publie en `touches`. Un Dispel du MJ se joue sur chacun.
        if ($sort->type === 'degats' && data_get($sort->effet, 'zone') !== null) {
            return $etat->position_x === null
                ? collect()
                : $this->sorts->figuresDeZone(
                    $quete, $sort, $etat->personnage, $etat, $this->sorts->casesChoisies($sort, $option),
                )['monstres']->values();
        }

        if (! empty(($sort->effet ?? [])[self::EFFET_RAYON])) {
            $direction = (string) data_get($option, 'parametres.direction', '');

            // Une direction inconnue : c'est `rayonDeSort()` qui répondra 422.
            if (! isset(Rayon::DIRECTIONS[$direction]) || $etat->position_x === null) {
                return collect();
            }

            $vises = collect();

            foreach ($this->casesDuRayon($quete, (int) $etat->position_x, (int) $etat->position_y, $direction) as $case) {
                foreach ($this->monstresSur($quete, $case['x'], $case['y']) as $instance) {
                    $vises->put((int) $instance->id, $instance);
                }
            }

            return $vises->values();
        }

        if (data_get($sort->effet, 'zone') === 'salle_du_lanceur') {
            return $etat->position_x === null
                ? collect()
                : $this->monstresDeLaSalleDeCase($quete, (int) $etat->position_x, (int) $etat->position_y)->values();
        }

        if (in_array($sort->type, ['degats', 'mental'], true) || ! empty($sort->effet['oublie_sort'])) {
            $cible = $this->cibleSort($quete, $option, $parametres);

            return $cible['type'] === 'monstre' ? collect([$cible['monstre']]) : collect();
        }

        return collect();
    }

    /**
     * Le sort retombe sur son lanceur (*Mirror Magic*) : la MÊME option, dont la liste
     * blanche des cibles ne contient plus que le héros — `cibleSort()` la relit comme
     * pour n'importe quel tir sur un compagnon, et c'est la branche « héros » de chaque
     * effet qui répond (défense, résistance, protections), sans règle de plus.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function viserLeLanceur(Personnage $lanceur, array $option, array $parametres): array
    {
        $option['parametres']['cibles'] = [['type' => 'heros', 'id' => (int) $lanceur->id, 'nom' => $lanceur->nom]];
        $parametres['cible_id'] = (int) $lanceur->id;
        $parametres['cible_type'] = 'heros';

        return [$option, $parametres];
    }

    /**
     * Les monstres actifs et révélés qui partagent la salle — ou le couloir — d'une case :
     * ce que balaie un sort de zone. UN seul corps, lu par `sortDeZone()` et par la
     * couture du MJ (`monstresVisesParSort()`).
     *
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    private function monstresDeLaSalleDeCase(Quete $quete, int $x, int $y): \Illuminate\Support\Collection
    {
        $salle = $this->salleDeCase($quete, $x, $y);

        return $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->with('monstre')->get()
            ->filter(fn (InstanceMonstre $i) => $i->position_x !== null
                && $this->salleDeCase($quete, (int) $i->position_x, (int) $i->position_y) === $salle);
    }

    /**
     * Rejette (422) un sort offensif si la cible n'est pas dans la ligne de vue
     * du lanceur, figures interposées bloquantes (mêmes règles que le menu).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     */
    private function verifierLigneDeVueSort(Quete $quete, EtatPersonnageQuete $etat, array $option, array $parametres): void
    {
        if ($etat->position_x === null) {
            return;
        }

        $cible = $this->cibleSort($quete, $option, $parametres);

        if ($cible['type'] === 'monstre') {
            $instance = $cible['monstre'];
            $e = $instance->monstre->emprise();
            [$tx, $ty, $l, $h] = [(int) $instance->position_x, (int) $instance->position_y, (int) $e['l'], (int) $e['h']];
        } elseif ($cible['type'] === 'danger') {
            // La brume de la mort (2026-10-23) : sa case, relue dans la couche ; `entreeBrume()` refuse une brume inactive.
            $brume = app(MoteurDanger::class)->entreeBrume($quete, (int) $cible['index']);
            [$tx, $ty, $l, $h] = [(int) $brume['x'], (int) $brume['y'], 1, 1];
        } else {
            [$tx, $ty, $l, $h] = [(int) $cible['etat']->position_x, (int) $cible['etat']->position_y, 1, 1];
        }

        // FAVEUR « Deadeye » (Hopekins Rest) : revalidée ici comme au menu.
        $visible = FabriqueGrille::pour($quete)->ligneDeVueEmprise(
            (int) $etat->position_x, (int) $etat->position_y, $tx, $ty, $l, $h,
            figuresBloquent: $this->faveurs->figuresBloquentPour($etat->personnage),
        );

        if (! $visible) {
            throw ValidationException::withMessages([
                'parametres' => 'Cible hors de vue : une figure interposée bloque la ligne de vue.',
            ]);
        }
    }

    /**
     * Sort de dégâts (Boule de Feu, Trait de Feu, Génie) : dés de combat de
     * l'effet JSON du catalogue contre la défense de la cible (règles de
     * combat de base), À DISTANCE. ⚠ Cible UNIQUE depuis le 2026-10-09 : la liste
     * légale ne porte que des monstres (`MoteurSorts::ciblesLegales()`), donc la
     * branche héros plus bas n'est plus atteinte par ce chemin ; le tir ami de
     * zone ne passe pas par ici (il a son propre routage).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    /**
     * RÉSISTANCE AUX DÉS ROUGES (sorts de feu, René 2026-09-02) : la cible lance
     * `$des` d6 BRUTS et chaque **5 ou 6** annule 1 point de dégât.
     *
     * ⚠ Le d6 brut, jamais une face de combat : nos faces regroupent 4-5 en
     * bouclier blanc, ce qui avalerait la moitié de la règle (même précaution
     * que le venin). Le plancher est 0 — on n'inflige pas de dégât négatif.
     *
     * @return array{degats: int, faces: list<int>, annules: int}
     */
    private function reduireParDesRouges(int $degats, int $des): array
    {
        $faces = [];
        $annules = 0;

        for ($i = 0; $i < $des; $i++) {
            $face = $this->des->d6();
            $faces[] = $face;

            if (DeRouge::reussit($face)) {
                $annules++;
            }
        }

        return ['degats' => max(0, $degats - $annules), 'faces' => $faces, 'annules' => $annules];
    }

    private function sortDegats(Quete $quete, Sort $sort, array $option, array $parametres, ?Personnage $lanceur = null): array
    {
        return $this->frapperSortDegats($quete, $sort, $this->cibleSort($quete, $option, $parametres), $lanceur);
    }

    /**
     * LA FRAPPE D'UN SORT DE DÉGÂTS SUR UNE FIGURE — le point de passage unique, appelé par la cible unique (`sortDegats()`)
     * et par chaque figure d'une zone (`sortDeZoneDegats()`) : une seule règle de dégât, de défense et de réduction.
     *
     * Trois manières de frapper, lues sur l'effet :
     *  - `resistance: des_rouges` : un montant FIXE que la cible réduit à coups de d6 bruts (feu) ;
     *  - `degats_fixes` seul : un montant FIXE, sans aucun dé, sans défense (Morsure du Froid — « cannot defend ») ;
     *  - sinon `des_degats` dés de combat contre la défense de la figure, si `defense_applicable` la lui accorde.
     *
     * @param  array<string, mixed>  $cible  la figure, au format de `cibleSort()` : `{type: monstre, monstre}` ou `{type: heros, personnage, etat}`
     * @return array<string, mixed>
     */
    private function frapperSortDegats(Quete $quete, Sort $sort, array $cible, ?Personnage $lanceur = null): array
    {
        $des = (int) data_get($sort->effet, 'des_degats', MoteurSorts::DES_DEGATS_DEFAUT[$sort->nom] ?? 1);

        // Les deux sorts de FEU ne lancent pas de dés d'attaque : ils infligent
        // un montant FIXE que la cible réduit à coups de d6 bruts (cartes
        // officielles, doc 16 §3bis). Le chemin est donc entièrement distinct de
        // `Engine\Combat` — comme `degats_fixes` l'est déjà pour les artefacts.
        $desRouges = data_get($sort->effet, 'resistance') === MotsClesSort::RESISTANCE_DES_ROUGES;

        // MIND EN DÉFENSE (*Arrows of the Night*, Spells of Darkness,
        // 2026-10-06) : « The target defends with as many dice as they have
        // Mind Points. Monsters with 0 Mind points may not roll defense. »
        // Un combat NORMAL (boucliers comptés comme toujours) où seul le
        // NOMBRE de dés de défense change de source — ni un remplacement par
        // des dés rouges (`desRouges` ci-dessus), ni un jet binaire
        // (`jet_mind`, réservé aux sorts `mental`).
        $resistanceMind = data_get($sort->effet, 'resistance') === MotsClesSort::RESISTANCE_DES_MIND;

        // `bonus_degats_sort` (Puissance brute du magicien, Marque du damné du
        // warlock) : un bonus PLAT sur les dégâts d'un sort offensif.
        //
        // ⚠ Il porte aussi sur le tir ami, et c'est voulu : le sort ne sait pas
        // qui il touche, et un magicien qui frappe plus fort frappe plus fort
        // ses compagnons aussi (doc 02 §5, S3).
        $bonusDegatsSort = $lanceur === null ? 0 : $this->talents->valeur($lanceur, 'bonus_degats_sort');

        // Modificateur de jet SANS événement propre (groupe 3, 2026-09-25) :
        // pas de popup, mais le jet qu'il a modifié porte `modificateurs`.
        $modificateursSort = [];
        if ($bonusDegatsSort > 0 && $lanceur !== null) {
            $noeudDegatsSort = $this->talents->noeud($lanceur, 'bonus_degats_sort');

            if ($noeudDegatsSort !== null) {
                $modificateursSort[] = ['source' => $noeudDegatsSort->nom, 'valeur' => $bonusDegatsSort, 'sur' => 'degats'];
            }
        }

        if ($cible['type'] === 'monstre') {
            /** @var InstanceMonstre $instance */
            $instance = $cible['monstre'];

            // Un sort de FEU brûle : le troll cesse définitivement de régénérer
            // (« damage done by fire is permanent and cannot be regenerated »).
            // Marqué avant la résolution — la brûlure ne dépend pas des dégâts
            // encaissés, seulement de la nature du sort reçu.
            if (($sort->effet['type_degat'] ?? null) === TypeDegat::FEU && ! $instance->brule) {
                $instance->update(['brule' => true]);
            }

            // Résistance magique (capacité boss) : +2 dés de défense contre les sorts de dégâts.
            $bonusResistance = $this->dread->bonusDefenseResistanceMagique($instance);

            // `defense_applicable` PILOTE désormais le jet de défense au lieu de
            // seulement le décrire : un sort qui la met à false frappe sans que
            // la cible puisse parer. Par défaut true — comportement inchangé
            // pour les trois sorts de dégâts actuels.
            //
            // ⚠ `resistanceMind` : « defends with as many dice as Mind Points »
            // REMPLACE le calcul habituel (stats + conditions), jamais la
            // résistance magique du boss qui s'y ajouterait sinon deux fois —
            // la carte ne parle que du nombre de dés de Mind, rien d'autre.
            $defense = ! ($sort->effet['defense_applicable'] ?? true)
                ? 0
                : ($resistanceMind ? (int) $instance->pv_mind : $instance->defenseEffective() + $bonusResistance);

            if ($desRouges) {
                // ⚠ La Résistance magique du boss (+2 dés de défense contre les
                // sorts) n'a plus de jet de défense où s'appliquer : elle devient
                // autant de dés rouges SUPPLÉMENTAIRES. Ne rien faire l'aurait
                // silencieusement éteinte contre les deux sorts de feu, ce qui
                // est exactement le genre de capacité qui cesse de marcher sans
                // que personne ne le voie.
                $reduction = $this->reduireParDesRouges(
                    (int) data_get($sort->effet, 'degats_fixes', 0) + $bonusDegatsSort,
                    (int) data_get($sort->effet, 'des_resistance', 0) + $bonusResistance,
                );

                // UNIQUE point de passage de la mort d'un monstre — un
                // monstre à PHASES n'y meurt pas, il adopte la forme suivante.
                // `$lanceur` en 5e argument : FAVEUR « Peacekeeper » si ce
                // sort de feu achève réellement la cible (chemin resté muet
                // jusqu'au 2026-10-08, la résistance aux dés rouges n'ayant
                // jamais été câblée aux deux anciens branchements).
                $resultatMort = $this->degats->infligerAMonstre(
                    $instance, $reduction['degats'], MoteurDegats::SOURCE_SORT_HEROS, ['sort' => $sort->nom],
                    $lanceur,
                );
                $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_ENDORMI);

                return [
                    'degats_fixes' => (int) data_get($sort->effet, 'degats_fixes', 0),
                    'bonus_degats_sort' => $bonusDegatsSort,
                    'bonus_resistance_magique' => $bonusResistance,
                    'cible' => ['type' => 'monstre', 'instance_id' => $instance->id, 'nom' => $instance->nomAffiche()],
                    'des_resistance' => $reduction['faces'],
                    'degats_annules' => $reduction['annules'],
                    'degats' => $reduction['degats'],
                    'pv_body_apres' => $resultatMort['pv_body'],
                    'cible_vaincue' => $resultatMort['vaincu'],
                    'changement_phase' => $resultatMort['changement_phase'],
                    'reaction_monstre' => $resultatMort['reaction'],
                    'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
                    ...($modificateursSort !== [] ? ['modificateurs' => $modificateursSort] : []),
                ];
            }

            // MONTANT FIXE SANS DÉ (Morsure du Froid, 2026-11-13 — « This spell causes 1 Body Point of damage … The victim
            // cannot defend against the attack ») : ni dé d'attaque, ni défense, ni résistance magique — la carte ne donne
            // qu'un nombre. Le même point de passage des dégâts de monstre (`infligerAMonstre()`) et le même réveil qu'un coup.
            if (data_get($sort->effet, 'degats_fixes') !== null) {
                $resultatMort = $this->degats->infligerAMonstre(
                    $instance, (int) data_get($sort->effet, 'degats_fixes') + $bonusDegatsSort,
                    MoteurDegats::SOURCE_SORT_HEROS, ['sort' => $sort->nom], $lanceur,
                );
                $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_ENDORMI);

                return [
                    'degats_fixes' => (int) data_get($sort->effet, 'degats_fixes'),
                    'bonus_degats_sort' => $bonusDegatsSort,
                    'cible' => ['type' => 'monstre', 'instance_id' => $instance->id, 'nom' => $instance->nomAffiche()],
                    'degats' => $resultatMort['degats'],
                    'pv_body_apres' => $resultatMort['pv_body'],
                    'cible_vaincue' => $resultatMort['vaincu'],
                    'changement_phase' => $resultatMort['changement_phase'],
                    'reaction_monstre' => $resultatMort['reaction'],
                    'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
                    ...($modificateursSort !== [] ? ['modificateurs' => $modificateursSort] : []),
                ];
            }

            $resultat = (new Combat($this->des))->resoudreAttaque(
                desAttaque: $des,
                desDefense: $defense,
                typeDefenseur: TypeFigurine::Monstre,
                pvBodyDefenseur: (int) $instance->pv_body,
            )->avecDegatsAjoutes($bonusDegatsSort);

            // UNIQUE point de passage de la mort d'un monstre — un monstre à
            // PHASES n'y meurt pas, il adopte la forme suivante. `$lanceur`
            // en 5e argument : FAVEUR « Peacekeeper » lue LÀ (2026-10-08),
            // jamais plus par un second appel ici — voir MoteurDegats.
            $resultatMort = $this->degats->infligerAMonstre(
                $instance, $resultat->degats, MoteurDegats::SOURCE_SORT_HEROS, ['sort' => $sort->nom],
                $lanceur,
            );

            // Être attaqué réveille un monstre endormi (doc 02 §7).
            $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_ENDORMI);

            return [
                'des_degats' => $des,
                'bonus_degats_sort' => $bonusDegatsSort,
                'bonus_resistance_magique' => $bonusResistance,
                'cible' => [
                    'type' => 'monstre',
                    'instance_id' => $instance->id,
                    'nom' => $instance->nomAffiche(),
                ],
                'touches' => $resultat->touches,
                'boucliers' => $resultat->boucliers,
                'degats' => $resultat->degats,
                'pv_body_apres' => $resultatMort['pv_body'],
                'cible_vaincue' => $resultatMort['vaincu'],
                'changement_phase' => $resultatMort['changement_phase'],
                'reaction_monstre' => $resultatMort['reaction'],
                'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
                ...$resultat->pourJournal(),
                ...($modificateursSort !== [] ? ['modificateurs' => $modificateursSort] : []),
            ];
        }

        /** @var Personnage $heros */
        $heros = $cible['personnage'];

        // Anneau de Feu : « prevents the wearer from being affected by the next
        // two Fire spells ». Immunité TOTALE, avant tout jet — un héros protégé
        // ne lance même pas sa défense.
        $typeDegat = $sort->effet['type_degat'] ?? null;

        if ($this->sorts->absorbeDegat($heros, $typeDegat)) {
            return [
                'des_degats' => $des,
                'tir_ami' => true,
                'absorbe' => true,
                'degats' => 0,
                'immunite_degat' => $typeDegat,
                'cible' => ['type' => 'heros', 'personnage_id' => $heros->id, 'nom' => $heros->nom],
                'pv_body_apres' => (int) $heros->pv_body,
                'faces_attaque' => [],
                'faces_defense' => [],
            ];
        }

        // MONTANT FIXE SANS DÉ, tir ami (Morsure du Froid et ses zones, 2026-11-13) : le héros ne se défend pas, et ne lance
        // rien. Les modificateurs de pièce et de talent (`dernierModificateurs()`) sont publiés comme pour un dé.
        if (data_get($sort->effet, 'degats_fixes') !== null && ! $desRouges) {
            $subis = $this->degats->infligerAHeros(
                $heros, (int) data_get($sort->effet, 'degats_fixes') + $bonusDegatsSort,
                MoteurDegats::SOURCE_TIR_AMI, ['sort' => $sort->nom],
            );
            $modificateurs = $this->degats->dernierModificateurs();
            $this->sorts->reveillerHeros($heros);

            if ((int) $heros->pv_body === 0 && $subis > 0) {
                $cible['etat']->update(['tombe' => true]); // C4
            }

            return [
                'degats_fixes' => (int) data_get($sort->effet, 'degats_fixes'),
                'bonus_degats_sort' => $bonusDegatsSort,
                'tir_ami' => true,
                'cible' => ['type' => 'heros', 'personnage_id' => $heros->id, 'nom' => $heros->nom],
                'degats' => $subis,
                'pv_body_apres' => (int) $heros->fresh()->pv_body,
                'cible_tombee' => (int) $heros->fresh()->pv_body === 0 && $subis > 0,
                ...($modificateurs !== [] ? ['modificateurs' => $modificateurs] : []),
            ];
        }

        if ($desRouges) {
            // Tir ami : le héros résiste EXACTEMENT comme un monstre (S3) — la
            // symétrie est la règle du projet, et le sort ne sait pas qui il
            // touche.
            $reduction = $this->reduireParDesRouges(
                (int) data_get($sort->effet, 'degats_fixes', 0) + $bonusDegatsSort,
                (int) data_get($sort->effet, 'des_resistance', 0),
            );

            $subis = $this->degats->infligerAHeros(
                $heros, $reduction['degats'], MoteurDegats::SOURCE_TIR_AMI, ['sort' => $sort->nom],
            );
            $this->sorts->reveillerHeros($heros);

            if ((int) $heros->fresh()->pv_body === 0 && $subis > 0) {
                $cible['etat']->update(['tombe' => true]); // C4
            }

            return [
                'degats_fixes' => (int) data_get($sort->effet, 'degats_fixes', 0),
                'tir_ami' => true,
                'cible' => ['type' => 'heros', 'personnage_id' => $heros->id, 'nom' => $heros->nom],
                'des_resistance' => $reduction['faces'],
                'degats_annules' => $reduction['annules'],
                // ⚠ Relu APRÈS application, jamais repris du calcul : un
                // écouteur de `HerosVaSubirDegats` a pu réduire le coup.
                'degats' => $subis,
                'pv_body_apres' => (int) $heros->fresh()->pv_body,
            ];
        }

        // Même règle qu'en face : `defense_applicable` pilote, et un héros visé
        // par un tir ami se défend exactement comme un monstre (S3). Même
        // substitution `resistanceMind` que côté monstre juste au-dessus.
        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: $des,
            desDefense: ! ($sort->effet['defense_applicable'] ?? true)
                ? 0
                : ($resistanceMind ? (int) $heros->pv_mind : $this->sorts->desDefenseHeros($heros)),
            typeDefenseur: TypeFigurine::Heros,
            pvBodyDefenseur: (int) $heros->pv_body,
        )->avecDegatsAjoutes($bonusDegatsSort);

        $subis = $this->degats->infligerAHeros(
            $heros, $resultat->degats, MoteurDegats::SOURCE_TIR_AMI, ['sort' => $sort->nom],
        );
        $modificateurs = $this->degats->dernierModificateurs();
        $this->sorts->reveillerHeros($heros); // être attaqué réveille

        if ((int) $heros->pv_body === 0 && $subis > 0) {
            $cible['etat']->update(['tombe' => true]); // C4
        }

        return [
            'des_degats' => $des,
            'tir_ami' => true,
            'cible' => ['type' => 'heros', 'personnage_id' => $heros->id, 'nom' => $heros->nom],
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            // ⚠ Les DÉGÂTS et la CHUTE sont relus après application, jamais
            // repris de `$resultat` : celui-ci porte ce que `Engine\Combat` a
            // calculé AVANT qu'un écouteur de `HerosVaSubirDegats` ait pu
            // réduire le coup. Publier le calcul plutôt que le fait ferait
            // mentir le journal dès la première réaction portée.
            'degats' => $subis,
            'pv_body_apres' => (int) $heros->pv_body,
            'cible_tombee' => (int) $heros->pv_body === 0 && $subis > 0,
            ...($modificateurs !== [] ? ['modificateurs' => $modificateurs] : []),
            ...$resultat->pourJournal(),
        ];
    }

    /**
     * SORT DE DÉGÂTS DE ZONE d'un héros (Morsure du Froid, 2026-11-13 ; Tempête de Glace, lot 3) : chaque figure de la zone
     * est frappée SÉPARÉMENT, par la frappe qui sert au sort visant une seule figure (`frapperSortDegats()`) — montant fixe
     * ou dés, défense selon `defense_applicable`, immunités et réductions de pièce comprises.
     *
     * Les figures, leur liste et leur ordre viennent de `MoteurSorts::figuresDeZone()`, LE calcul que le menu publie en
     * `touches`. Le carré (zone `carre_2x2`) est celui de l'entrée choisie, lu dans `$option` — déjà validé par `entreeChoisie()`.
     * Rien à frapper ⇒ 422 : une entrée n'est offerte que si `touches` est non vide, et une liste périmée ne doit pas
     * consommer le sort pour rien.
     *
     * Contrat : `docs/contrat-api.md`, « Les sorts de ZONE d'un héros ». Le payload dit la zone (`zone`, le mot du catalogue),
     * ses cases (`cases`) et ce qu'a encaissé chaque figure (`resultats`) — rien d'autre.
     *
     * @param  array<string, mixed>  $option
     * @return array{zone: string, cases: list<array{x: int, y: int}>, resultats: list<array<string, mixed>>}
     */
    private function sortDeZoneDegats(Quete $quete, Sort $sort, Personnage $lanceur, EtatPersonnageQuete $etat, array $option): array
    {
        $figures = $this->sorts->figuresDeZone(
            $quete, $sort, $lanceur, $etat, $this->sorts->casesChoisies($sort, $option),
        );

        if ($figures['heros']->isEmpty() && $figures['monstres']->isEmpty()) {
            throw ValidationException::withMessages([
                'option_id' => "{$sort->nom} : aucune figure dans sa zone — rien à frapper.",
            ]);
        }

        $resultats = [];

        foreach ($figures['heros'] as $etatHeros) {
            $frappe = $this->frapperSortDegats($quete, $sort, [
                'type' => 'heros', 'personnage' => $etatHeros->personnage, 'etat' => $etatHeros,
            ], $lanceur);

            $resultats[] = $this->resultatDeZone(
                ['type' => 'heros', 'id' => (int) $etatHeros->personnage_id, 'nom' => (string) $etatHeros->personnage->nom],
                $frappe,
            );
        }

        foreach ($figures['monstres'] as $instance) {
            $frappe = $this->frapperSortDegats($quete, $sort, ['type' => 'monstre', 'monstre' => $instance], $lanceur);

            $resultats[] = $this->resultatDeZone(
                ['type' => 'monstre', 'id' => (int) $instance->id, 'nom' => $instance->nomAffiche()],
                $frappe,
            );
        }

        return ['zone' => (string) $sort->effet['zone'], 'cases' => $figures['cases'], 'resultats' => $resultats];
    }

    /**
     * Une entrée de `resultats` : la figure, ce qu'elle a encaissé, et les seules décisions que le fil doit dire — l'absorption,
     * la réduction de pièce, la chute. Le tout lu sur le résultat de `frapperSortDegats()`, jamais recalculé.
     *
     * @param  array{type: string, id: int, nom: string}  $cible
     * @param  array<string, mixed>  $frappe
     * @return array<string, mixed>
     */
    private function resultatDeZone(array $cible, array $frappe): array
    {
        return [
            'cible' => $cible,
            'degats' => (int) ($frappe['degats'] ?? 0),
            'pv_body_apres' => (int) ($frappe['pv_body_apres'] ?? 0),
            'cible_vaincue' => (bool) ($frappe['cible_vaincue'] ?? $frappe['cible_tombee'] ?? false),
            ...(! empty($frappe['absorbe']) ? ['absorbe' => true] : []),
            ...(isset($frappe['modificateurs']) ? ['modificateurs' => $frappe['modificateurs']] : []),
        ];
    }

    /**
     * Sort mental (Sommeil, Tempête — S2 binaire) : la cible résiste avec un
     * jet de Mind (PV de Mind pour un monstre, attribut Mind pour un héros ;
     * Mind 0 = immunisé). Échec → condition :
     *  - monstre endormi : ne joue plus tant qu'il n'est pas attaqué ;
     *  - monstre sous Tempête : n'attaque pas à son prochain tour ;
     *  - héros (tir ami) : condition du catalogue posée (Endormi / Étourdi),
     *    levée à l'attaque pour Endormi — sans blocage d'action côté héros
     *    au MVP (documenté).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function sortMental(Quete $quete, Sort $sort, array $option, array $parametres, ?Personnage $lanceur = null): array
    {
        // ZONE « salle ou couloir du lanceur » (Flamme hypnotique) : le sort ne
        // se cible pas, il balaie. Traité avant tout, puisqu'il n'a pas de
        // `cible` unique à résoudre.
        if (($sort->effet['zone'] ?? null) === 'salle_du_lanceur' && $lanceur !== null) {
            return $this->sortDeZone($quete, $sort, $lanceur);
        }

        $cible = $this->cibleSort($quete, $option, $parametres);

        // BRUME DE LA MORT (2026-10-23) : la TEMPÊTE la détruit, et n'a AUCUN autre effet sur elle — ni tour sauté, ni jet de
        // Mind (*Return of the Witch Lord* q. 3 : « can only be destroyed by a tempest spell »). Un sort qui ne la détruit pas
        // n'a aucun candidat : `null` ici serait une cible périmée, refusée. Le payload est journalisé par `resoudreSort()`.
        if ($cible['type'] === 'danger') {
            $payload = $lanceur === null ? null : app(MoteurDanger::class)->detruireParSort($quete, $lanceur, (int) $cible['index'], $sort->nom);

            if ($payload === null) {
                throw ValidationException::withMessages(['parametres' => 'Cible invalide : ce sort ne détruit pas ce danger.']);
            }

            return $payload;
        }

        $mind = $cible['type'] === 'monstre'
            ? (int) $cible['monstre']->pv_mind
            : (int) $cible['personnage']->attribut_mind;

        // `resistance` PILOTE la façon dont la cible résiste. Un seul mot
        // aujourd'hui — `jet_mind`, le jet binaire de Engine\SortMental — et il
        // reste le défaut : la clé décrivait jusqu'ici ce que `type = mental`
        // imposait de toute façon. La lire ici permet d'en ajouter d'autres
        // sans toucher au routage par type.
        $resistance = (string) ($sort->effet['resistance'] ?? MotsClesSort::RESISTANCE_JET_MIND);

        if (! in_array($resistance, MotsClesSort::RESISTANCES, true)) {
            throw ValidationException::withMessages([
                'option_id' => "Résistance inconnue pour {$sort->nom} : {$resistance}.",
            ]);
        }

        // AUCUNE résistance au LANCER : l'effet s'applique sans jet. Deux sorts
        // y passent, pour deux raisons différentes — Tempête n'a aucun jet du
        // tout, Sommeil en a un mais APRÈS (la rupture, posée par
        // `appliquerEffetMental()` puis rejouée à chaque tour du monstre). Dans
        // les deux cas le sort PREND. Même forme de charge utile que le seuil de
        // Mind juste en dessous : `succes` et `faces` restent absents, il n'y a
        // pas eu de jet de résistance à raconter ici.
        if ($resistance === MotsClesSort::RESISTANCE_AUCUNE
            || $resistance === MotsClesSort::RESISTANCE_RUPTURE_PAR_MIND) {
            return $this->appliquerEffetMental(
                $sort, $cible, $this->payloadSortMental($cible, $mind, true),
            );
        }

        // SEUIL DE MIND : « may be cast on any monster […] IF THE MONSTER HAS
        // FROM 1 TO 3 MIND POINTS. The monster falls asleep IMMEDIATELY »
        // (Sommeil profond, répertoire elfique). Deux règles en une : au-delà
        // du seuil le sort ne prend pas du tout, et en deçà il n'y a AUCUN jet
        // de résistance — c'est automatique. Un Mind 0 reste hors de portée,
        // comme partout ailleurs.
        $seuil = $sort->effet['seuil_mind_max'] ?? null;

        if ($seuil !== null) {
            $applicable = $mind >= 1 && $mind <= (int) $seuil;

            $payload = $this->payloadSortMental($cible, $mind, $applicable);

            if (! $applicable) {
                return $payload;
            }

            return $this->appliquerEffetMental($sort, $cible, $payload);
        }

        $resultat = (new SortMental($this->des))->resoudre($mind);

        $payload = [
            'cible' => $cible['type'] === 'monstre'
                ? [
                    'type' => 'monstre',
                    'instance_id' => $cible['monstre']->id,
                    'nom' => $cible['monstre']->nomAffiche(),
                ]
                : ['type' => 'heros', 'personnage_id' => $cible['personnage']->id, 'nom' => $cible['personnage']->nom],
            'mind_cible' => $mind,
            'issue' => $resultat->issue->value,
            'succes' => $resultat->succes,
            'difficulte' => $resultat->difficulte,
            'faces' => array_map(fn ($face) => $face->value, $resultat->faces),
            'effet_applique' => $resultat->effetApplique(),
        ];

        if (! $resultat->effetApplique()) {
            return $payload;
        }

        return $this->appliquerEffetMental($sort, $cible, $payload);
    }

    /**
     * Sort de ZONE : toute figure de la salle (ou du couloir) du lanceur, LUI
     * EXCEPTÉ, jette 1 d6 contre son Mind.
     *
     * « A figure that rolls equal to or less than its Mind Points is
     * unaffected. Rolling a number GREATER than its Mind Points means that the
     * figure is paralyzed. » Un Mind élevé protège donc.
     *
     * ⚠ **Mind 0 = IMMUNISÉ**, et non touché à coup sûr comme la lettre du
     * jeton le laisserait croire (correction de René, 2026-08-12). C'est une
     * attaque MENTALE : la règle générale du jeu s'applique, celle qui interdit
     * *Sommeil* « against mummies, zombies, or skeletons » (LR p. 8) — et si
     * elle l'interdit, c'est précisément parce que ces trois-là ont Mind 0
     * (reference/16 §4.4). Un mort-vivant n'a pas d'esprit à hypnotiser. C'est
     * aussi ce que fait `Engine\SortMental` partout ailleurs : traiter cette
     * carte autrement aurait ouvert une exception que rien ne justifie.
     *
     * ⚠ « EVERY figure » : monstres ET héros ET alliés. Le tir ami est assumé
     * (doc 02 §5, S3) ; épargner les compagnons serait une invention.
     *
     * @return array<string, mixed>
     */
    private function sortDeZone(Quete $quete, Sort $sort, Personnage $lanceur): array
    {
        // ⚠ La règle de ce chemin — **1 d6 par figure, touchée si le dé dépasse
        // son Mind** — est portée par le chemin lui-même, pas par une clé.
        // `jet_contre_mind` l'a décrite jusqu'au 2026-08-13 sans que personne ne
        // la lise : retirée, comme `cout` et `heros_ou_soi` avant elle. C'est
        // `zone: salle_du_lanceur` qui route ici.
        //
        // Dette nommée : le jour où un sort de zone infligera des DÉGÂTS plutôt
        // qu'une condition, ce routage devra se scinder — il applique
        // aujourd'hui le jet mental à tout ce qui passe.

        $lanceurId = (int) $lanceur->id;

        $etatLanceur = $quete->etatsPersonnages()->where('personnage_id', $lanceurId)->first();

        if ($etatLanceur?->position_x === null) {
            return ['zone' => true, 'touches' => []];
        }

        $salle = $this->salleDeCase($quete, (int) $etatLanceur->position_x, (int) $etatLanceur->position_y);
        $touches = [];

        // Héros de la même zone, lanceur excepté.
        foreach ($quete->etatsPersonnages()->with('personnage')->get() as $etat) {
            if ($etat->personnage === null || $etat->personnage_id === $lanceurId || $etat->position_x === null) {
                continue;
            }

            if ($this->salleDeCase($quete, (int) $etat->position_x, (int) $etat->position_y) !== $salle) {
                continue;
            }

            $mind = (int) $etat->personnage->attribut_mind;

            if ($mind === 0) {
                continue; // sans esprit, rien à hypnotiser
            }

            $de = $this->des->d6();

            if ($de > $mind) {
                $this->sorts->appliquerConditionCatalogue($etat->personnage, $sort->effet['condition_appliquee'], $sort);
                $touches[] = ['type' => 'heros', 'nom' => $etat->personnage->nom, 'de' => $de];
            }
        }

        // Monstres de la même zone — la liste que la couture du MJ lit aussi
        // (`monstresDeLaSalleDeCase()`) : « qui ce sort balaie » n'a qu'un corps.
        foreach ($this->monstresDeLaSalleDeCase($quete, (int) $etatLanceur->position_x, (int) $etatLanceur->position_y) as $instance) {
            // IMMUNITÉS (`MotsClesAdversaires`) : une créature « immune to all spell effects »
            // (Guardian Effigy) ou immunisée à la condition que ce sort poserait (Bloomrot Scion :
            // sommeil, tour perdu) n'est pas touchée — et la salle le SAIT : annoncé, sans jet.
            // TERROR (Magrian) : la zone du lanceur ne la touche pas non plus, pour le héros qui la lance.
            if ($this->sorts->sortRefuseSur($instance->immunitesSorts(), $sort)
                || $this->sorts->terrorisePour($instance, $lanceur)
                || array_intersect($this->sorts->conditionsPoseesSurMonstre($sort), $instance->monstre->conditionsImmunisees()) !== []) {
                $touches[] = ['type' => 'monstre', 'instance_id' => $instance->id,
                    'nom' => $instance->nomAffiche(), 'immunise' => true];

                continue;
            }

            $mind = (int) $instance->pv_mind;

            // Momies, zombies, squelettes : Mind 0, donc hors d'atteinte d'un
            // sort mental — la même raison qui interdit Sommeil contre eux.
            if ($mind === 0) {
                continue;
            }

            $de = $this->des->d6();

            if ($de > $mind) {
                // Flamme hypnotique (zone) pose `paralyse` AVEC une durée
                // (catalogue « Paralysé » = 3 tours) — sans quoi la créature
                // restait paralysée pour le reste de la quête (voir MoteurSorts).
                $this->sorts->poserConditionMonstre(
                    $instance,
                    (string) $sort->effet['condition_monstre'],
                    $this->sorts->dureeConditionMonstre($sort),
                );
                // ⚠ L'INSTANCE aussi : c'est elle qui porte le portrait, et le nom
                // AFFICHÉ vient de l'habillage IA — il ne retrouve aucune ligne de
                // catalogue. Lu par `SceneDeTable` (.table.scene).
                $touches[] = ['type' => 'monstre', 'instance_id' => $instance->id,
                    'nom' => $instance->nomAffiche(), 'de' => $de];
            }
        }

        return ['zone' => true, 'salle' => $salle, 'touches' => $touches];
    }

    /**
     * Indice de la salle contenant cette case, ou null si c'est un couloir.
     * Deux figures « dans le même couloir » partagent donc la valeur null —
     * une approximation assumée : nos couloirs n'ont pas d'identifiant de zone.
     */
    private function salleDeCase(Quete $quete, int $x, int $y): ?int
    {
        return Salles::indexDe((array) data_get($quete->carte?->grille, 'salles', []), $x, $y);
    }

    /**
     * Payload d'un sort mental résolu SANS jet (chemin `seuil_mind_max`).
     *
     * @param  array<string, mixed>  $cible
     * @return array<string, mixed>
     */
    private function payloadSortMental(array $cible, int $mind, bool $applique): array
    {
        return [
            'cible' => $cible['type'] === 'monstre'
                ? ['type' => 'monstre', 'instance_id' => $cible['monstre']->id, 'nom' => $cible['monstre']->nomAffiche()]
                : ['type' => 'heros', 'personnage_id' => $cible['personnage']->id, 'nom' => $cible['personnage']->nom],
            'mind_cible' => $mind,
            'sans_jet' => true,
            'effet_applique' => $applique,
        ];
    }

    /**
     * Pose l'effet d'un sort mental sur sa cible. Extrait pour être partagé
     * entre le chemin AVEC jet de résistance et le chemin à seuil de Mind.
     *
     * @param  array<string, mixed>  $cible
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function appliquerEffetMental(Sort $sort, array $cible, array $payload): array
    {

        $conditionNom = data_get($sort->effet, 'condition_appliquee');

        if ($cible['type'] === 'monstre') {
            if ($conditionNom === 'Endormi') {
                $this->sorts->poserConditionMonstre($cible['monstre'], MoteurSorts::MONSTRE_ENDORMI);

                // « The spell can be broken AT ONCE or on a future turn » : la
                // première tentative a lieu tout de suite, avant même que le
                // monstre ait rejoué (carte doc 16 §3bis). Le sort a bien pris —
                // il est simplement rompu dans la foulée si un 6 sort.
                if (data_get($sort->effet, 'resistance') === MotsClesSort::RESISTANCE_RUPTURE_PAR_MIND) {
                    $rupture = $this->sorts->tenterRuptureSommeil($cible['monstre']);

                    $payload['rupture_immediate'] = $rupture['rompu'];
                    $payload['des_rupture'] = $rupture['faces'];

                    // ⚠ LA VÉRITÉ (verdict 2026-10-09 §2) : `effet_applique` dit si la
                    // condition est EN VIGUEUR une fois le sort lancé. Rompue sur-le-champ,
                    // le monstre n'est pas endormi — afficher `effet_applique: true` +
                    // `condition: "Endormi"` à côté d'un `rupture_immediate: true`
                    // faisait croire le contraire. `condition` reste la condition VISÉE
                    // par le sort (même convention que les sorts de Dread), et le fil
                    // dit « endormi… puis réveillé aussitôt ».
                    if ($rupture['rompu']) {
                        $payload['effet_applique'] = false;
                    }
                }
            }
            if ((bool) data_get($sort->effet, 'saute_tour', false)) {
                $this->sorts->poserConditionMonstre($cible['monstre'], MoteurSorts::MONSTRE_SAUTE_TOUR);
                $conditionNom ??= 'Étourdi';
            }

            // Clé GÉNÉRIQUE (2026-08-12) : chaque condition de monstre était
            // jusqu'ici câblée en dur, un `if` par sort. `condition_monstre`
            // ouvre la liste — Terreur du Warlock, Ralentissement elfique — et
            // 422 sur un mot inconnu plutôt que de poser une condition muette.
            $conditionMonstre = data_get($sort->effet, 'condition_monstre');

            if (is_string($conditionMonstre)) {
                if (! in_array($conditionMonstre, MoteurSorts::CONDITIONS_MONSTRE, true)) {
                    throw ValidationException::withMessages([
                        'option_id' => "Condition de monstre inconnue : « {$conditionMonstre} ».",
                    ]);
                }

                // Durée relue sur le catalogue (Ralenti/Paralysé = 3 tours) via
                // le nom que LE SORT déclare (`condition_appliquee`) — jamais
                // câblée en dur ici, sinon une correction du catalogue
                // n'atteindrait pas les conditions déjà posées en jeu. `terrifie`
                // (Terreur → Apeuré, duree_defaut 0) reste sans compteur, faute
                // de source exploitable — voir `MoteurSorts::dureeConditionMonstre()`.
                $this->sorts->poserConditionMonstre(
                    $cible['monstre'],
                    $conditionMonstre,
                    $this->sorts->dureeConditionMonstre($sort),
                );
                $conditionNom ??= ucfirst($conditionMonstre);
            }
        } else {
            $conditionNom ??= 'Étourdi'; // Tempête côté héros : perd_prochain_tour (catalogue)
            $this->sorts->appliquerConditionCatalogue($cible['personnage'], $conditionNom, $sort);
        }

        $payload['condition'] = $conditionNom;

        return $payload;
    }

    /**
     * Sort utilitaire (effet direct, sans opposition — doc 02 §5) : soins
     * plafonnés, Traverser la Pierre, ou buff posé en personnage_conditions
     * (source `sort:{Nom}`) et relu aux résolutions d'attaque / défense /
     * déplacement.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    /**
     * Soin de zone : le lanceur et tous les héros qu'il VOIT.
     *
     * La ligne de vue est la seule portée du sort — pas de rayon en cases.
     * Un héros tombé et soigné au-dessus de 0 se relève, comme au soin simple.
     *
     * @return array<string, mixed>
     */
    private function soinDeZone(Quete $quete, Personnage $lanceur, EtatPersonnageQuete $etat, int $soin): array
    {
        $grille = $this->grille($quete);
        $soignes = [];

        foreach ($quete->etatsPersonnages()->with('personnage')->get() as $cible) {
            $heros = $cible->personnage;

            if ($heros === null || $cible->position_x === null) {
                continue;
            }

            $visible = $cible->personnage_id === $lanceur->id || $grille->ligneDeVue(
                (int) $etat->position_x, (int) $etat->position_y,
                (int) $cible->position_x, (int) $cible->position_y,
            );

            if (! $visible) {
                continue;
            }

            $avant = (int) $heros->pv_body;
            $apres = min((int) $heros->pv_body_max, $avant + $soin);

            if ($apres === $avant) {
                continue;
            }

            $heros->update(['pv_body' => $apres]);

            $releve = $apres > 0 && $cible->tombe;

            if ($releve) {
                $cible->update(['tombe' => false]);
            }

            $soignes[] = ['personnage_id' => $heros->id, 'nom' => $heros->nom, 'soin' => $apres - $avant, 'releve' => $releve];
        }

        return ['zone' => true, 'soignes' => $soignes];
    }

    private function sortUtilitaire(
        Quete $quete,
        Personnage $lanceur,
        EtatPersonnageQuete $etat,
        Sort $sort,
        array $option,
        array $parametres,
    ): array {
        $effet = $sort->effet ?? [];

        // TRÉSOR SANS PÉRIL : « enables a hero to pick cards from the treasure
        // deck, ignoring all wandering monster and hazard cards, until they
        // pick a card showing gold, a potion, gems, or jewels. »
        if (! empty($effet[self::EFFET_PIOCHE_SANS_PERIL])) {
            return $this->piocherSansPeril($quete, $lanceur, $etat);
        }

        // TRÉSOR CONVOITÉ (*Treasure Horde*, Spells of Detection, 2026-10-06) :
        // « You may cast this spell instead of drawing a treasure card to
        // draw 3 treasure cards. You may shuffle any of the drawn cards back
        // into the treasure deck and keep the rest. »
        if (! empty($effet['pioche_triple'])) {
            return $this->piocherTresorConvoite($quete, $lanceur, $etat);
        }

        // Soin de ZONE : « You and all the heroes that you see restore up to 2
        // lost Body Points each » (Chant de guérison du Barde). Le lanceur
        // COMPRIS — il se voit toujours lui-même —, et sans jamais dépasser le
        // maximum de chacun.
        if (isset($effet['soin_pv_body']) && ($effet['zone'] ?? null) === 'heros_en_vue') {
            return $this->soinDeZone($quete, $lanceur, $etat, (int) $effet['soin_pv_body']);
        }

        // RÉCUPÉRATION PSYCHIQUE : « This spell restores all lost Mind Points to
        // the spellcaster or any one hero the spellcaster chooses. »
        //
        // ⚠ TOUS les points perdus, donc le maximum — pas un montant, d'où une
        // clé distincte de `soin_pv_mind`, qui lui est chiffré (Potion de
        // restauration supérieure).
        //
        // ⚠ RÉVEILLÉE (2026-09-06, confirmée 2026-09-10) : le PRODUCTEUR
        // (`MoteurDegats::infligerMindAHeros()`) a désormais un appelant réel —
        // Gel de l'Esprit (`MoteurDread::sortDreadMind()`) — donc ce parchemin
        // rend bien autre chose que 0 dès qu'un héros a subi une perte de Mind
        // en quête, exactement comme la moitié Mind de la Restauration
        // supérieure. ⚠ PLUS « comme la branche Mind de `resoudreRelever()` »
        // (texte retiré le 2026-10-01) : cette branche a disparu le même jour
        // que la chute à 0 Mind — « relever » ne soigne plus que le Body.
        if (! empty($effet[self::EFFET_RESTAURE_PV_MIND])) {
            $cible = $this->cibleSort($quete, $option, $parametres);
            /** @var Personnage $heros */
            $heros = $cible['personnage'];

            $avant = (int) $heros->pv_mind;
            $heros->update(['pv_mind' => (int) $heros->pv_mind_max]);

            return [
                'cible' => ['type' => 'heros', 'personnage_id' => $heros->id, 'nom' => $heros->nom],
                'soin_pv_mind' => (int) $heros->pv_mind_max - $avant,
                'pv_mind_apres' => (int) $heros->pv_mind_max,
                // ÉTAT DE CHOC (René, 2026-10-01) : « if the creature later
                // restores Mind Points, they are no longer in shock ». Un
                // effet automatique que rien n'annonce est injouable — le fil
                // doit dire que le choc se lève, pas seulement que le Mind
                // remonte.
                'choc_leve' => $avant === 0 && (int) $heros->pv_mind_max > 0,
            ];
        }

        // Soin du Corps / Eau de Guérison : +4 PV Body, PLAFONNÉ au maximum.
        if (isset($effet['soin_pv_body'])) {
            $cible = $this->cibleSort($quete, $option, $parametres);

            // FLAMME DE ZARGON (mode classique, lot E2 — G0052 q. 13) : l'Eau de Guérison sur une figure flambante la TOUCHE,
            // sans dés de défense, un seul chiffre pour la sauver (`Classique\FlammeDeZargon`, par le point de passage des
            // dégâts). La cible n'est offerte qu'à ce sort, contre une telle figure (`MoteurSorts::ciblesLegales()`).
            if ($cible['type'] === 'monstre') {
                $frappe = $this->degats->infligerAMonstre($cible['monstre'], 1, MoteurDegats::SOURCE_SORT_HEROS,
                    ['sort' => $sort->nom, 'eau_de_guerison' => true], $lanceur);

                return [
                    'cible' => ['type' => 'monstre', 'instance_id' => $cible['monstre']->id, 'nom' => $cible['monstre']->nomAffiche()],
                    'flamme' => true,
                    'vaincu' => $frappe['vaincu'],
                ];
            }
            /** @var Personnage $heros */
            $heros = $cible['personnage'];

            $avant = (int) $heros->pv_body;
            $apres = min((int) $heros->pv_body_max, $avant + (int) $effet['soin_pv_body']);
            $heros->update(['pv_body' => $apres]);

            // Un héros tombé soigné au-dessus de 0 PV est relevé (C4).
            $releve = $apres > 0 && $cible['etat']->tombe;

            if ($releve) {
                $cible['etat']->update(['tombe' => false]);
            }

            return [
                'cible' => ['type' => 'heros', 'personnage_id' => $heros->id, 'nom' => $heros->nom],
                'soin' => $apres - $avant,
                'pv_body_apres' => $apres,
                // La décision publiée : le soin relève un héros à terre (le fil le dit).
                'releve' => $releve,
            ];
        }

        // ARRÊT DU TEMPS : « the spellcaster OR any one hero the spellcaster
        // chooses […] take another turn immediately after their current turn ».
        if (! empty($effet['tour_supplementaire'])) {
            $cibleTour = isset($option['parametres']['cibles'])
                ? $this->cibleSort($quete, $option, $parametres)
                : ['personnage' => $lanceur, 'etat' => $etat];

            $cibleTour['etat']->update(['tour_supplementaire' => true]);

            return [
                'cible' => ['type' => 'heros', 'personnage_id' => $cibleTour['personnage']->id,
                    'nom' => $cibleTour['personnage']->nom],
                'tour_supplementaire' => true,
            ];
        }

        // Buff (Courage, Peau de Pierre, Voile de Brume, Vent Véloce) : cible
        // héros si le sort est ciblé, sinon le lanceur lui-même.
        $cibleBuff = isset($option['parametres']['cibles'])
            ? $this->cibleSort($quete, $option, $parametres)['personnage']
            : $lanceur;

        $condition = $this->sorts->appliquerBuff($cibleBuff, $sort);

        return [
            'cible' => ['type' => 'heros', 'personnage_id' => $cibleBuff->id, 'nom' => $cibleBuff->nom],
            'condition' => $condition->nom,
            'source' => MoteurSorts::PREFIXE_SOURCE.$sort->nom,
            // QUAND le buff prend fin — décidé par `DureeEffet::libelle()`, jamais
            // redérivé du mot-clé par un client ou par le fil.
            'duree_texte' => DureeEffet::libelle(data_get($sort->effet, 'duree')),
        ];
    }

    /**
     * Traverser la Pierre : « danger de rester bloqué dans la roche massive »
     * (Witch Lord, reference/18_extensions.md §3).
     *
     * Le héros qui TERMINE son mouvement dans la roche tombe (0 PV). Notre
     * moteur n'a pas de mort instantanée — il n'a que `tombe`, à terre et
     * relevable (décision de René, 2026-08-06) —, mais l'issue est de fait
     * fatale : atteindre un compagnon PRIS DANS UN MUR demande le même sort.
     *
     * Volontairement indépendant du buff : on juge la case, pas l'intention.
     * Un héros qu'un autre effet déposerait dans la roche tomberait pareillement.
     */
    private function verifierRocheMortelle(EtatPersonnageQuete $etat): void
    {
        if ($etat->tombe || $etat->position_x === null || $etat->quete === null) {
            return;
        }

        $carte = $etat->quete->carte;

        if ($carte === null
            || ! Grille::depuisCarte($carte)->estRoche((int) $etat->position_x, (int) $etat->position_y)) {
            return;
        }

        $etat->update(['tombe' => true]);
        $etat->personnage?->update(['pv_body' => 0]);
    }

    /**
     * Cible d'un sort : parametres.cible_id (+ cible_type monstre|heros si
     * un monstre et un héros partagent le même id) doit figurer dans les
     * CIBLES LÉGALES de l'option (le menu fait autorité, S3 : les héros y
     * figurent pour les sorts offensifs — tir ami).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array{type: string, monstre?: InstanceMonstre, personnage?: Personnage, etat?: EtatPersonnageQuete}
     */
    private function cibleSort(Quete $quete, array $option, array $parametres): array
    {
        $cibleId = (int) ($parametres['cible_id'] ?? 0);
        $cibleType = $parametres['cible_type'] ?? null;

        $candidats = array_values(array_filter(
            (array) data_get($option, 'parametres.cibles', []),
            fn ($c) => (int) ($c['id'] ?? 0) === $cibleId
                && ($cibleType === null || ($c['type'] ?? null) === $cibleType),
        ));

        if ($cibleId < 1 || count($candidats) !== 1) {
            throw ValidationException::withMessages([
                'parametres' => 'Cible requise : parametres.cible_id (et cible_type monstre|heros si ambigu) parmi les cibles légales du sort.',
            ]);
        }

        // BRUME DE LA MORT (2026-10-23) : la cible est un INDEX de la couche `dangers`, non une figure. Seuls les sorts qui la
        // détruisent en ont (`MoteurSorts::ciblesLegales()`) ; `sortMental()` la traite avant toute lecture de monstre.
        if ($candidats[0]['type'] === 'danger') {
            return ['type' => 'danger', 'index' => $cibleId - 1];
        }

        if ($candidats[0]['type'] === 'monstre') {
            // `revele` autant qu'`actif` : un monstre dormant (salle non
            // découverte) n'est pas une cible légale — garde-fou contre un menu
            // périmé (reprise) dont la liste de cibles pointe un monstre
            // redevenu dormant/éloigné dans le monde restauré.
            $instance = $quete->instancesMonstres()
                ->whereKey($cibleId)
                ->where('etat', 'actif')
                ->where('revele', true)
                ->with('monstre')
                ->first();

            if ($instance === null) {
                throw ValidationException::withMessages(['parametres' => 'Cible invalide : ce monstre n\'est plus une cible active et visible.']);
            }

            return ['type' => 'monstre', 'monstre' => $instance];
        }

        $etatCible = $quete->etatsPersonnages()
            ->where('personnage_id', $cibleId)
            ->with('personnage')
            ->first();

        if ($etatCible === null) {
            throw ValidationException::withMessages(['parametres' => 'Cible invalide : ce héros ne participe pas à la quête.']);
        }

        return ['type' => 'heros', 'personnage' => $etatCible->personnage, 'etat' => $etatCible];
    }

    /**
     * L'ENTRÉE choisie dans la liste d'une option, et la liste blanche qui va
     * avec (René, 2026-09-01).
     *
     * Une option de menu ne porte plus un sort, un parchemin ou un objet : elle
     * porte la LISTE de ceux qui sont jouables, et le client renvoie la `cle`
     * de celui qu'il a choisi. C'est le patron des `cibles`, un cran plus haut —
     * et il vaut par la même raison : l'identifiant d'option ne porte plus la
     * légalité du sous-choix, donc valider l'option contre le menu ne le valide
     * plus. Sans cette vérification, un client lancerait un sort de son
     * répertoire AVEC LES CIBLES D'UN AUTRE — hors ligne de vue, et hors du
     * typage de cible que `ciblesLegales()` avait calculé.
     *
     * ⚠ `disponible: false` (sort épuisé) est dans la liste pour être GRISÉ à
     * l'écran, jamais pour être choisi : le résolveur le refuse.
     *
     * L'entrée retenue REMPLACE ensuite `parametres` : elle en a exactement la
     * forme (`sort_id`, `cibles`, `mode`, `porte`, `inventaire_id`), si bien que
     * tout l'aval — ciblage, ligne de vue, mode porte — continue de lire ce
     * qu'il a toujours lu.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function entreeChoisie(array $option, array $parametres, string $liste): array
    {
        $entrees = (array) data_get($option, "parametres.{$liste}", []);
        $cle = (string) ($parametres['cle'] ?? '');

        foreach ($entrees as $entree) {
            if ((string) ($entree['cle'] ?? '') !== $cle || $cle === '') {
                continue;
            }

            if (($entree['disponible'] ?? true) !== true) {
                throw ValidationException::withMessages([
                    'parametres' => 'Ce choix est épuisé : il est affiché pour information, pas pour être joué.',
                ]);
            }

            return $entree;
        }

        throw ValidationException::withMessages([
            'parametres' => 'Choix requis : parametres.cle doit désigner une entrée de la liste proposée.',
        ]);
    }

    /** Sort du catalogue pointé par l'option (parametres.sort_id du menu). */
    private function sortDeLOption(array $option): Sort
    {
        return Sort::find((int) data_get($option, 'parametres.sort_id', 0))
            ?? throw ValidationException::withMessages(['option_id' => 'Option de sort invalide (sort_id inconnu).']);
    }

    /**
     * Piège visé par une option Désamorcer / Franchir : il doit être DÉTECTÉ
     * et orthogonalement adjacent au héros (parametres.piege du MenuMoteur).
     *
     * @param  array<string, mixed>  $option
     * @return array{index: int, x: int, y: int, piege: Piege|null}
     */
    private function piegeCible(Quete $quete, EtatPersonnageQuete $etat, array $option): array
    {
        $x = (int) data_get($option, 'parametres.piege.x', -1);
        $y = (int) data_get($option, 'parametres.piege.y', -1);

        if ($quete->carte !== null && $etat->position_x !== null) {
            foreach ($this->pieges->detectesAdjacents($quete->carte, (int) $etat->position_x, (int) $etat->position_y) as $candidat) {
                if ($candidat['x'] === $x && $candidat['y'] === $y) {
                    return $candidat;
                }
            }
        }

        throw ValidationException::withMessages([
            'option_id' => 'Aucun piège détecté adjacent à cette position.',
        ]);
    }

    /**
     * Dialogue / action narrative / attente : journal seulement, la mise en
     * récit revient au MJ IA (avec repli neutre).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /**
     * Équiper / ranger une pièce en PLEINE QUÊTE (doc 01 §149) : action du tour
     * (créneau ACTION → forfait le déplacement restant, E1). Réutilise le service
     * Equipement (mêmes garde-fous deux-mains / capacité de sac qu'au hub).
     *
     * ⚠ Depuis 2026-09-18 (sous-choix), `equiper` / `ranger` ne portent plus
     * UNE pièce chacun : ils portent `parametres.pieces[]`.
     * `entreeChoisie()` revalide `parametres.cle` contre CETTE liste — le
     * même garde-fou qu'un sort ou un objet, sinon un client équiperait une
     * pièce qui n'a jamais figuré au menu (un sac vidé entre-temps, par
     * exemple).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreEquipement(Groupe $groupe, Personnage $personnage, array $option, array $parametres, array $acteur, bool $equiper): array
    {
        $entree = $this->entreeChoisie($option, $parametres, 'pieces');
        $ligneId = (int) ($entree['inventaire_id'] ?? 0);
        $ligne = $personnage->inventaire()->with('objet')->whereKey($ligneId)->first();

        if ($ligne === null) {
            throw ValidationException::withMessages(['option_id' => 'Objet introuvable dans le sac de ce héros.']);
        }

        $slot = null;

        if ($equiper) {
            // Une arme à une main porte DEUX slots utiles dans l'entrée : le
            // menu ouvre alors le troisième niveau (choix de main) côté
            // manette, et c'est `parametres.emplacement` qui revient ici.
            // ⚠ Revalidé contre les slots DE CETTE ENTRÉE — pas contre
            // `Equipement::slotsPossibles()` en général : deux pièces du même
            // sac peuvent avoir des slots utiles différents selon ce qui est
            // déjà porté (`echangeUtile()` a tranché au menu), et le
            // résolveur ne fait que revérifier ce qu'il a déjà publié.
            $slots = (array) ($entree['slots'] ?? []);
            $slot = $parametres['emplacement'] ?? ($slots[0] ?? null);

            if (! in_array($slot, $slots, true)) {
                throw ValidationException::withMessages([
                    'parametres' => 'Main invalide : ce choix ne fait pas partie des emplacements proposés pour cette pièce.',
                ]);
            }
        }

        $ligne = $equiper
            ? $this->equipement->equiper($personnage, $ligne, $slot)
            : $this->equipement->desequiper($personnage, $ligne);

        // DÉGUISEMENT (mode classique, lot K6 ; René, 2026-11-19) : ÉQUIPER une armure interdite le fait perdre.
        if ($equiper) {
            app(\App\Partie\Classique\Deguisement::class)->surEquipement($groupe, EtatPersonnageQuete::enQuete($personnage), $personnage);
        }

        $payload = [
            'type' => $equiper ? 'equiper' : 'desequiper',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'objet' => $ligne->objet?->nom,
            'emplacement' => $ligne->emplacement,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * La SÉANCE d'échange avec un allié adjacent (doc 01 §7, révision René
     * 2026-09-17, `docs/contrat-api.md` « Gérer son inventaire EN QUÊTE »).
     *
     * ⚠ `entreeChoisie()` revalide `parametres.cle` (`"heros:{id}"`) contre la
     * liste PUBLIÉE `allies[]` — whitelist n°1, l'allié lui-même. La whitelist
     * n°2 (chaque `inventaire_id`/`vers_personnage_id` de `transferts[]`) est
     * revalidée PAR MOUVEMENT dans {@see SeanceEchange::resoudre()}, qui juge
     * aussi la capacité des DEUX sacs sur leur ÉTAT FINAL — rien de tout cela
     * n'est redit ici, un seul point de passage pour cette règle.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreEchange(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $parametres, array $acteur): array
    {
        $option['parametres'] = $this->entreeChoisie($option, $parametres, 'allies');
        $allieId = (int) str_replace('heros:', '', (string) data_get($option, 'parametres.cle', ''));

        // Revalidé ici et non seulement au menu : l'allié a pu tomber, OU
        // S'ÉLOIGNER, entre la génération du menu et la soumission de la
        // séance (l'adjacence fait partie de la légalité, pas seulement
        // d'être encore debout) — même garde que l'ancienne cible d'un don.
        $allieEtat = $quete->etatsPersonnages()
            ->where('personnage_id', $allieId)->where('tombe', false)
            ->with('personnage')->first();

        $encoreAdjacent = $allieEtat !== null && $allieEtat->personnage !== null
            && $allieEtat->position_x !== null && $etat->position_x !== null
            && Grille::sontAdjacentes(
                (int) $allieEtat->position_x, (int) $allieEtat->position_y,
                (int) $etat->position_x, (int) $etat->position_y,
            carte: $quete->carte,
        );

        if (! $encoreAdjacent) {
            throw ValidationException::withMessages(['parametres' => 'Cet allié ne peut plus participer à l\'échange.']);
        }

        $allie = $allieEtat->personnage;
        $transferts = (array) ($parametres['transferts'] ?? []);

        $resultat = $this->seanceEchange->resoudre($personnage, $allie, $transferts);

        $payload = [
            'type' => 'echanger',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'avec' => $allie->nom,
            'donne' => $resultat['donne'],
            'recu' => $resultat['recu'],
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Jeter un ou plusieurs exemplaires d'une ligne du sac (doc 01 §7) —
     * DESTRUCTION définitive : le moteur n'a aucune couche d'objets posés au
     * sol, même précédent que l'arme lancée (`consommerArmeLancee()` supprime
     * la pièce). La confirmation est du ressort de la manette, jamais du
     * résolveur.
     *
     * ⚠ `quantite` (règle R2, révision René 2026-09-17) est REBORNÉE ici
     * contre la ligne EN BASE, jamais contre le `quantite` publié par le menu
     * — la pile a pu bouger entre la proposition et la soumission (ce geste
     * étant justement gratuit et répétable dans le même tour). Un champ
     * numérique est la plus facile des whitelists à contourner.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreJeter(Groupe $groupe, Personnage $personnage, array $option, array $parametres, array $acteur): array
    {
        $option['parametres'] = $this->entreeChoisie($option, $parametres, 'objets');
        $ligne = $personnage->inventaire()->with('objet')
            ->whereKey((int) data_get($option, 'parametres.inventaire_id', 0))->first();

        if ($ligne === null || in_array($ligne->emplacement, Equipement::SLOTS, true)) {
            throw ValidationException::withMessages(['option_id' => "Cet objet n'est pas dans votre sac."]);
        }

        $quantiteDemandee = $parametres['quantite'] ?? 1;

        if (! is_numeric($quantiteDemandee) || (int) $quantiteDemandee < 1) {
            throw ValidationException::withMessages(['parametres' => 'Quantité invalide : au moins 1.']);
        }

        $quantite = (int) $quantiteDemandee;

        if ($quantite > (int) $ligne->quantite) {
            throw ValidationException::withMessages([
                'parametres' => "Il n'y en a pas autant dans le sac : {$ligne->quantite} au maximum.",
            ]);
        }

        $objet = $ligne->objet;

        if ($quantite >= (int) $ligne->quantite) {
            $ligne->delete();
        } else {
            $ligne->decrement('quantite', $quantite);
        }

        $payload = [
            'type' => 'jeter',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'objet' => $objet?->nom,
            'quantite' => $quantite,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    private function resoudreNarratif(Groupe $groupe, array $option, array $acteur): array
    {
        // ⚠ AUCUNE journalisation ici. `ChoixController` a déjà consigné le
        // choix (type `choix`, « source de vérité rejouable »), et une action
        // narrative n'a pas d'autre résultat que le choix lui-même : le
        // rejournaliser sous le MÊME type produisait deux événements
        // identiques et faisait avancer `sequence` deux fois (constaté en
        // partie réelle le 2026-08-13 : Krogar, `attendre`, seq 18 et 19).
        //
        // Les autres résolveurs journalisent bien, mais sous un type
        // SÉMANTIQUE (`action`, `combat`, `jet`) — un choix, une trace typée.
        return [
            'type' => $option['type'],
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
        ];
    }

    /**
     * MUR DE GLACE (Ice Wall, sort du boss — plan glace phase 2) : l'ATTAQUE
     * qui manquait à `MoteurDread::endommagerMurDeGlace()`. Cette dernière
     * était écrite, publique et testée DIRECTEMENT — mais aucun geste de héros
     * ne l'atteignait (dette nommée par l'agent qui l'a écrite, exactement la
     * forme d'`actionner_levier` avant qu'aucun gabarit ne pose de levier).
     *
     * « Encaisse un dé de combat par attaque, jusqu'à 5 crânes cumulés » —
     * UN dé, un CRÂNE compte, comme un coup qui porte. Le mur n'oppose AUCUNE
     * défense : `endommagerMurDeGlace()` ignore toute autre face.
     *
     * ⚠ `MoteurDread::endommagerMurDeGlace()` interdit — appelée, jamais
     * modifiée. Elle journalise DÉJÀ la rupture (`glace_dissipee`, raison
     * `brisee`) : ne JAMAIS dupliquer cette annonce ici, la table verrait le
     * mur se briser deux fois dans le même fil.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreBriserGlace(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        array $option,
        array $acteur,
    ): array {
        $x = (int) ($option['parametres']['x'] ?? -1);
        $y = (int) ($option['parametres']['y'] ?? -1);

        $face = $this->des->deCombat();
        $brisee = $this->dread->endommagerMurDeGlace($quete, $x, $y, $face);

        $payload = [
            'type' => 'briser_glace',
            'personnage' => $personnage->nom,
            'x' => $x,
            'y' => $y,
            'face' => $face->value,
            'brisee' => $brisee,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Frapper une brume de la mort (2026-10-23, *Return of the Witch Lord* q. 3 : « not affected by normal weapons. It
     * can only be destroyed by a tempest spell or by the Spirit Blade »). Le coup se joue AU CONTACT orthogonal, depuis le
     * menu ; la Lame des Esprits la détruit, une autre arme ne lui fait rien (`MoteurDanger::frapperAvecArme()`).
     *
     * ⚠ Le contact est revérifié ICI, et l'index d'une brume périmée refusé (`entreeBrume()`) : le menu ne propose que
     * ce que le résolveur accepte.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreFrapperDanger(Groupe $groupe, Quete $quete, Personnage $personnage, array $option, array $acteur): array
    {
        $index = (int) ($option['parametres']['danger'] ?? -1);
        $moteur = app(MoteurDanger::class);
        $brume = $moteur->entreeBrume($quete, $index);
        $etat = $quete->etatsPersonnages()->where('personnage_id', $personnage->id)->first();

        if ($etat === null || ! Grille::sontAdjacentes((int) $etat->position_x, (int) $etat->position_y, (int) $brume['x'], (int) $brume['y'], carte: $quete->carte)) {
            throw ValidationException::withMessages(['option_id' => 'Cette brume n\'est pas au contact du héros.']);
        }

        return $moteur->frapperAvecArme($groupe, $quete, $personnage, $index, $this->armeEnMain($personnage));
    }

    /**
     * Attaque un meuble à PV/défense (2026-10-04) — Crystal Cluster (*Jungles
     * of Delthrak*, « can be destroyed as a monster […] with 6 Body Points »,
     * « cannot defend »), Haut Autel et Coffres du Dread (*Wizards of
     * Morcar*, « may be attacked using normal combat », « rolls 6 Defend
     * dice »). TROISIÈME voie de destruction du mobilier, après la fouille et
     * le jet de Body de `resoudreJet()` — celle-ci se retente SANS LIMITE,
     * exactement comme on refrapperait un monstre qui tient encore debout.
     *
     * ⚠ Dés d'attaque = `personnage->des_attaque`, la COLONNE qui porte déjà
     * la classe, l'arme en main, la Forge et les talents passifs (même
     * référence que `frapper()` documente pour le dual-wielding) — PAS les
     * bonus CONDITIONNELS de `frapper()` (Furie, flanquement, Élan…) : tous
     * supposent un adversaire qui riposte ou une tactique de meute, et aucune
     * source de ce meuble n'évoque leur emploi contre lui. En état de CHOC
     * (0 PV de Mind), le héros tombe au même plancher de 1 dé qu'au combat
     * ordinaire (`Personnage::estEnChoc()`) — un meuble ne lui rend pas sa
     * lucidité.
     *
     * ⚠ Défend comme un HÉROS (boucliers BLANCS), pas comme un monstre : c'est
     * la SEULE couleur que les sources de ce chantier précisent (« Barriers
     * defend […] by counting the white shields scored », G1504 p. 10) — rien
     * dans le Haut Autel ni les Coffres du Dread ne la contredit, et le
     * Crystal Cluster n'a de toute façon aucun dé à lancer.
     *
     * ⚠ « Ce que la destruction déclenche » s'arrête ICI à la carte (la pièce
     * cesse de bloquer mouvement et vue, `FabriqueGrille::pour()`) et au
     * journal — un déclenchement de QUÊTE (le sorcier qui jaillit du Coffre du
     * Dread, la quête gagnée à la chute du Haut Autel) est un fait de gabarit,
     * hors du périmètre générique de ce lecteur.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreAttaqueMobilier(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        array $option,
        array $acteur,
    ): array {
        $index = (int) ($option['parametres']['mobilier'] ?? -1);
        $entree = ($quete->carte->grille['mobilier'] ?? [])[$index] ?? null;
        $type = $entree === null ? null : Mobilier::find((int) ($entree['mobilier_id'] ?? 0));

        if ($type === null || $type->pv_body === null || MoteurMobilier::estDetruite($entree)) {
            throw ValidationException::withMessages([
                'option_id' => 'Ce meuble n\'est plus là, ou ne se détruit pas au combat.',
            ]);
        }

        $pvAvant = MoteurMobilier::pvRestants($entree, $type);

        $desAttaque = $personnage->estEnChoc() ? 1 : max(0, (int) $personnage->des_attaque);

        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: $desAttaque,
            desDefense: (int) ($type->defense_dice ?? 0),
            typeDefenseur: TypeFigurine::Heros,
            pvBodyDefenseur: $pvAvant,
        );

        $etatMeuble = $this->mobilier->infligerDegats($quete->carte, $index, $resultat->degats, $personnage);

        $payload = [
            'type' => 'attaque_mobilier',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'mobilier' => $type->nom,
            'des_attaque' => $desAttaque,
            'des_defense' => (int) ($type->defense_dice ?? 0),
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $resultat->degats,
            'pv_body_avant' => $pvAvant,
            'pv_body_apres' => $etatMeuble['pv_restants'],
            'detruit' => $etatMeuble['detruit'],
            ...$resultat->pourJournal(),
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        // ÉLÉMENT-OBJECTIF détruit (René, 2026-10-09) : « When the High Altar
        // is destroyed […] Remove all remaining monsters from play. The quest
        // is won. » (G1504 p. 39). La quête se gagne ICI, sur le coup, sans
        // vote ni escalier : `terminerQuete()` reste le point de passage UNIQUE
        // des fins de quête, et l'appelant (`resoudre()`) rend la main SANS
        // jouer la fin de round — plus de monstres à jouer, la quête est close.
        if ($etatMeuble['detruit'] && ! empty($entree['objectif'])) {
            $payload = [...$payload, ...$this->gagnerParDestruction($groupe, $quete, $type, $acteur)];
        }

        return $payload;
    }

    /**
     * COCON (Jungles of Delthrak p. 4) : « A hero adjacent to a cocoon can spend
     * an action to destroy it, which removes the obstacle from board. »
     *
     * Aucun dé : l'action dépensée EST la destruction. ⚠ L'ADJACENCE est
     * re-validée ici contre la MÊME liste que celle du menu
     * (`MoteurMobilier::detruisiblesParActionAdjacents()`), jamais reconstruite :
     * un client qui rejouerait une option périmée ne détruirait pas un cocon
     * qu'il ne touche plus. `MoteurMobilier::detruire()` pose le drapeau commun
     * `detruit`, lu par la boucle UNIQUE de `FabriqueGrille::pour()` — la case
     * cesse de bloquer mouvement ET vue d'un seul geste.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreDestructionParAction(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $index = (int) ($option['parametres']['mobilier'] ?? -1);

        $cible = collect($this->mobilier->detruisiblesParActionAdjacents(
            $quete->carte, (int) $etat->position_x, (int) $etat->position_y,
        ))->firstWhere('index', $index);

        if ($cible === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Ce meuble n\'est plus là, n\'est pas à ton contact, ou ne se détruit pas d\'une action.',
            ]);
        }

        $this->mobilier->detruire($quete->carte, $index, $personnage);

        $payload = [
            'type' => 'detruire_par_action',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'mobilier' => $cible['nom'],
            'x' => (int) $cible['entree']['x'],
            'y' => (int) $cible['entree']['y'],
            'detruit' => true,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * La victoire par destruction de l'élément-objectif : annonce (texte de fin
     * du livret, traduit — scripté, jouable sans clé API), journal, puis fin de
     * quête. « Remove all remaining monsters from play » : la quête terminée,
     * ses monstres quittent le jeu avec elle (aucune instance n'est modifiée —
     * comme à toute victoire, ils ne sont plus jamais lus).
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function gagnerParDestruction(Groupe $groupe, Quete $quete, Mobilier $element, array $acteur): array
    {
        $fin = (array) (config("narration.fin_objectif.{$element->nom}") ?? config('narration.fin_objectif.defaut'));
        $texte = (string) ($fin['texte'] ?? '');

        Journal::ajouter($groupe, 'systeme', [
            'action' => 'objectif_detruit',
            'quete_id' => $quete->id,
            'element' => $element->nom,
            'texte' => $texte,
        ], $acteur);

        // Narré AVANT la bascule au hub (même raison que `terminerQuete()` :
        // `Evenement.quete_id` se résout depuis la quête courante).
        $this->diffuserRecit($groupe, $texte === '' ? null : [
            'texte' => $texte,
            'ambiance' => (string) ($fin['ambiance'] ?? 'victoire'),
            'url' => null,
        ]);

        return [
            'objectif_detruit' => ['nom' => $element->nom, 'texte' => $texte],
            'quete' => $this->terminerQuete($groupe, $quete),
        ];
    }

    /**
     * Relever un allié TOMBÉ adjacent (doc 03 §48 : relevable par un allié) :
     * le héros dépense son ACTION (créneau d'action depuis le 2026-10-09 — il
     * peut encore se déplacer avant ou après ; s'il a entamé son mouvement, le
     * reliquat est confisqué, voir `marquerCreneau()`), l'allié se remet debout à
     * 1 PV de Body et libère sa case. Empêche le blocage d'un couloir par une
     * figure tombée.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreRelever(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        // ARÈNE (René, 2026-11-10) : un mort est hors jeu (F9528 p. 12) — on ne relève pas, seuls les soins préviennent.
        // Un tournoi du mode classique aussi (`Groupe::estEnTournoi()`, lot TC1).
        if ($groupe->estEnTournoi()) {
            throw ValidationException::withMessages(['option_id' => 'Dans l\'arène, un combattant tombé est hors jeu : on ne le relève pas.']);
        }

        $cibleId = (int) ($option['cible_personnage_id'] ?? 0);

        $cible = $quete->etatsPersonnages()
            ->where('personnage_id', $cibleId)
            ->where('tombe', true)
            ->with('personnage')
            ->first();

        if ($cible === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucun allié tombé à relever.']);
        }

        $adjacent = Grille::sontAdjacentes(
            (int) $etat->position_x, (int) $etat->position_y,
            (int) $cible->position_x, (int) $cible->position_y,
        carte: $quete->carte,
    );

        if (! $adjacent) {
            throw ValidationException::withMessages(['option_id' => 'L\'allié tombé doit être sur une case adjacente.']);
        }

        // La case du tombé ne doit porter AUCUNE autre figure (un tombé n'occupe
        // plus sa case, donc un allié/monstre a pu s'y placer) : il faut de la
        // place pour qu'il se relève. La grille exclut déjà les tombés — la case
        // est « traversable » ssi personne d'autre ne s'y tient.
        //
        // ⚠ « Une AUTRE figure s'y tient-elle ? », pas « la case est-elle praticable ? » : un
        // héros enlisé (sables mouvants) gît sur une case qui ne se traverse pas, et
        // `estTraversable()` interdisait de le relever. Même question que `MenuMoteur`.
        if ($this->grille($quete, exceptPersonnageId: $cibleId)
            ->estOccupeeParFigure((int) $cible->position_x, (int) $cible->position_y)) {
            throw ValidationException::withMessages([
                'option_id' => 'Impossible de le relever : une autre figure occupe sa case.',
            ]);
        }

        // MODE CLASSIQUE (lot H1c, F9907 p. 8) : on relève en faisant boire une POTION DE SOIN — l'action est dépensée
        // (créneau de l'option), et ni l'un ni l'autre n'est au contact d'un monstre. Mêmes listes que le menu
        // (`MenuMoteur::potionsDeSoin()`, `aucunMonstreAuContact()`). `boire()` soigne la cible et la remet debout ; le
        // jeton crâne tombe avec (`EtatPersonnageQuete::booted()`).
        if ($groupe->estClassique()) {
            if (! MenuMoteur::aucunMonstreAuContact($quete, [
                ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y],
                ['x' => (int) $cible->position_x, 'y' => (int) $cible->position_y],
            ])) {
                throw ValidationException::withMessages(['option_id' => 'Impossible : un monstre est au contact.']);
            }
            $inventaireId = (int) data_get($option, 'parametres.inventaire_id', 0);
            $ligne = MenuMoteur::potionsDeSoin($personnage, $cible->personnage, $this->equipement)->firstWhere('id', $inventaireId);
            if ($ligne === null) {
                throw ValidationException::withMessages(['option_id' => 'Il faut une potion de soin pour relever un compagnon.']);
            }
            $nomPotion = (string) $ligne->objet->nom;
            $potion = app(MoteurPotions::class)->boire($personnage, $ligne, [], $cible->personnage);

            $payload = [
                'type' => 'relever',
                'option_id' => $option['id'],
                'libelle' => $option['libelle'] ?? null,
                'personnage_id' => $personnage->id,
                'cible' => $cible->personnage->nom,
                'cible_personnage_id' => $cibleId,
                'pv_body' => (int) $cible->personnage->fresh()->pv_body,
                'potion' => $nomPotion,
                'soin' => $potion,
            ];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // Debout à 1 POINT de Body (décision de René, 2026-08-06).
        //
        // ⚠ INTENTION, à ne pas « corriger » une troisième fois. Cette valeur a
        // déjà fait l'aller-retour : 1 PV → moitié des PV max (pour casser la
        // boucle « relevé/retombe ») → 1 PV. Le compromis est assumé parce que
        // `relever` n'est PAS une action de combat : c'est le dernier recours
        // quand il ne reste ni potion ni sort de soin, et on s'en sert
        // typiquement APRÈS l'engagement, pour ramener un compagnon. Hors
        // combat, repartir à 1 point ne boucle sur rien — rien ne frappe.
        // Relever au milieu d'une mêlée reste possible, et reste un pari.
        //
        // ⚠ BODY SEULEMENT depuis le 2026-10-01 (René REVIENT sur son
        // arbitrage du 2026-09-06). Cette méthode soignait aussi le Mind à 1
        // point quand il était à zéro — une branche que son propre commentaire
        // qualifiait de « correcte mais dormante », écrite en PRÉVISION du jour
        // où 0 Mind ferait tomber. Ce jour est venu ET reparti : 0 Mind met
        // désormais en ÉTAT DE CHOC (`Personnage::estEnChoc()`), qui ne fait
        // plus tomber — `tombe` ne peut donc plus valoir `true` pour cette
        // seule raison, et « relever » n'a plus de jauge d'esprit à soigner.
        // Un héros relevé ici qui reste à 0 Mind reste EN CHOC, debout : seul
        // un vrai soin de Mind (potion, sort) lève le choc, jamais ce geste.
        $soins = [];
        if ((int) $cible->personnage->pv_body <= 0) {
            $soins['pv_body'] = 1;
        }
        // ⚠ Tombé SANS jauge à zéro : on le remet debout, POINT — surtout pas
        // « pv_body = 1 ». Un héros peut être à terre avec des PV positifs (il
        // a bu sa potion de soin, qui ne relève pas ; il a chuté dans la roche),
        // et un repli à 1 lui RETIRERAIT des points au lieu de l'aider.
        $cible->update(['tombe' => false]);

        if ($soins !== []) {
            $cible->personnage->update($soins);
        }

        $payload = [
            'type' => 'relever',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'cible' => ['personnage_id' => $cible->personnage_id, 'nom' => $cible->personnage->nom],
            'pv_body' => (int) $cible->personnage->fresh()->pv_body,
            'pv_mind' => (int) $cible->personnage->fresh()->pv_mind,
            'jauges_relevees' => array_keys($soins),
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * La porte que l'option désigne, PARMI celles que ce héros atteint depuis sa case
     * (`MoteurPortes::portesFermeesAdjacentes()` ou `portesDePierreAdjacentes()`).
     * Le résolveur ne croit jamais l'option sur parole : la porte doit figurer dans la
     * liste que le menu a offerte depuis la même case. UN point de passage pour les
     * trois gestes de porte (ouvrir, forcer la pierre, Bénédiction de l'Oracle) — une
     * copie par geste aurait gardé le défaut « une seule porte » dans deux d'entre eux.
     *
     * @param  array<string, mixed>  $option
     * @param  list<array{index: int, porte: array<string, mixed>}>  $portes
     * @return array{index: int, porte: array<string, mixed>}|null
     */
    private function porteDesignee(array $option, array $portes): ?array
    {
        $x = (int) data_get($option, 'parametres.porte.x', -1);
        $y = (int) data_get($option, 'parametres.porte.y', -1);
        $cote = (string) data_get($option, 'parametres.porte.cote', 'e');

        foreach ($portes as $candidate) {
            if ((int) $candidate['porte']['x'] === $x
                && (int) $candidate['porte']['y'] === $y
                && (string) ($candidate['porte']['cote'] ?? 'e') === $cote) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Ouvrir une porte VERROUILLÉE par CLÉ au contact (doc 14 §3.3) : le héros
     * doit être adjacent à la porte et porter l'objet-clé. État persistant.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreOuvrirPorte(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        // La porte désignée doit être UNE des portes closes que ce héros atteint (le
        // menu les offre toutes, une option par porte) — pas seulement la première.
        $cible = $quete->carte === null ? null : $this->porteDesignee($option,
            $this->portes->portesFermeesAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y));

        if ($cible === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucune porte fermée adjacente à cette position.']);
        }

        // PORTES À TÉLÉPORTATION (*Castle of Mystery*, René 2026-11-20 : « on devrait téléporter quand on essaie d'ouvrir la
        // porte, la porte reste fermée mais le joueur est téléporté à la place ») : la porte ne s'ouvre pas, 2d6 désignent
        // la case d'arrivée. Une seule porte par tour (« Heroes may only pass through one door per turn! ») : le menu ne
        // l'offre plus ensuite (`Quete::porteTeleportationJouee()`).
        if ($quete->portesTeleportent()) {
            if ($quete->porteTeleportationJouee($etat)) {
                throw ValidationException::withMessages(['option_id' => 'Une seule porte par tour.']);
            }
            $saut = $this->teleporterParPorte($quete, $personnage, $etat);
            $etat->refresh();
            $etat->update(['capacites_tour' => [...(array) ($etat->capacites_tour ?? []), Quete::MARQUE_PORTE_TELEPORTATION]]);
            $payload = [
                'type' => 'porte_teleporte',
                'option_id' => $option['id'],
                'libelle' => $option['libelle'] ?? null,
                'personnage_id' => $personnage->id,
                'nom' => $personnage->nom,
                'porte' => ['x' => (int) $cible['porte']['x'], 'y' => (int) $cible['porte']['y'], 'cote' => (string) ($cible['porte']['cote'] ?? 'e')],
                ...($saut ?? ['total' => null, 'arrivee' => null]),
            ];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // Porte simplement CLOSE (E2) : ouverture à la main, sans clé. Sinon
        // (verrouillée) il faut la clé du verrou.
        $aMain = $this->portes->ouvrableAMain($cible['porte']);
        $verrou = (array) ($cible['porte']['verrou'] ?? []);

        if (! $aMain
            && (! in_array($verrou['type'] ?? null, MoteurPortes::VERROUS_A_CLE, true) || ! $this->portes->possedeCle($personnage, $verrou))) {
            throw ValidationException::withMessages(['option_id' => 'La clé requise est absente de l\'inventaire.']);
        }

        $cause = $aMain ? 'main' : 'cle';
        $this->portes->ouvrir($groupe, $quete->carte, $cible['index'], $cause, $acteur);

        // NOTE DE QUÊTE (mode classique, D3) : la porte de `quete.portes` qui vient de s'ouvrir.
        app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::OUVERTURE_PORTE, ['porte' => (int) $cible['index']], $personnage);

        // Comme au plateau : le contenu de la salle (monstres compris) se
        // révèle à l'OUVERTURE de la porte, pas en attendant qu'un héros y
        // mette les pieds (doc 06/14 — cf. decouvrirSalle pour le détail).
        foreach ($this->sallesAdjacentesPorte($quete, $cible['porte']) as $salleAdjacente) {
            $this->revelerSalle($groupe, $quete, $salleAdjacente, $personnage);
        }

        $payload = [
            'type' => 'ouvrir_porte',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'cause' => $cause,
            'porte' => ['x' => (int) $cible['porte']['x'], 'y' => (int) $cible['porte']['y'], 'cote' => (string) ($cible['porte']['cote'] ?? 'e')],
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        // PIÈGES DE PORTE (lot E4, *Spirit Queen's Torment* p. 8, quête 5 note B) : une porte OUVERTE À LA MAIN déclenche ses
        // pièges de porte armés, APRÈS son ouverture et la révélation de sa salle. Ce que la porte fait ensuite est dans les notes.
        $this->declencherPiegesDePorte($groupe, $quete, (int) $cible['index'], $personnage, $etat);

        return $payload;
    }

    /**
     * PIÈGES DE PORTE (mode classique, lot E4) : chaque piège ARMÉ de `pieges` qui porte le déclencheur `ouverture_porte` et
     * se pose sur une case de la porte qu'on vient d'ouvrir part, annoncé (`TamponAnnonces`, pas un second tampon). Le piège
     * ne fait que son signal `piege_declenche` : `NotesDeQuete` joue ce que la quête écrit (`ouvrir_porte`, `jouer_tour`).
     * Classique seulement : une quête RPG n'a jamais de piège de porte.
     */
    private function declencherPiegesDePorte(Groupe $groupe, Quete $quete, int $index, Personnage $personnage, EtatPersonnageQuete $etat): void
    {
        $carte = $quete->carte;
        $porte = $carte === null ? null : data_get($carte->grille, "portes.{$index}");

        if (! $quete->estConstruite() || ! is_array($porte)) {
            return;
        }

        foreach ((array) ($carte->grille['pieges'] ?? []) as $rang => $entree) {
            if (! in_array($entree['etat'] ?? null, \App\Partie\MoteurPieges::ETATS_ARMES, true)
                || data_get(\App\Models\Piege::find($entree['piege_id'] ?? null), 'effet.declencheur') !== 'ouverture_porte') {
                continue;
            }

            $sur = collect(\App\Partie\Grille::casesPorte($porte))->contains(fn (array $c) => (int) $c['x'] === (int) $entree['x']
                && (int) $c['y'] === (int) $entree['y']);

            if (! $sur) {
                continue;
            }

            $resultat = $this->pieges->declencherParNote($groupe, $carte, (int) $rang, $personnage, $etat);

            if ($resultat !== null) {
                app(TamponAnnonces::class)->annoncer($groupe, $resultat, ['type' => 'personnage', 'id' => $personnage->id, 'nom' => $personnage->nom]);
            }
        }
    }

    /**
     * JOUER TOUR (mode classique, lot E4, *Spirit Queen's Torment* p. 8, quête 5 note B : « the undead take a turn before the
     * heroes ») : les figures désignées par la note jouent leur tour MAINTENANT, comme une embuscade qui surgit
     * (`declencherEmbuscade()`), sans la révélation. Seules comptent les figures ACTIVES, RÉVÉLÉES et non contrôlées ; une figure
     * qu'aucune salle révélée n'a encore montrée ne joue pas. Chaque action est annoncée (`TamponAnnonces`).
     *
     * @param  list<InstanceMonstre>  $figures
     * @return list<string> les noms des figures qui ont joué
     */
    public function jouerTourDesFigures(Groupe $groupe, Quete $quete, array $figures): array
    {
        $joueurs = [];

        foreach ($figures as $figure) {
            $instance = $figure->fresh();

            if ($instance === null || $instance->etat !== 'actif' || ! $instance->revele || $instance->controle_par !== null) {
                continue;
            }

            $cibles = $this->ciblesDesMonstres($quete);

            if ($cibles->isEmpty()) {
                break;
            }

            $nom = $instance->nomAffiche();
            $action = $this->jouerMonstre($groupe, $quete, $instance->load('monstre'), $cibles);
            app(TamponAnnonces::class)->annoncer($groupe, $action, ['type' => 'monstre', 'id' => $instance->id, 'nom' => $nom]);
            $joueurs[] = $nom;
        }

        return $joueurs;
    }

    /**
     * PORTES À TÉLÉPORTATION `2d6` (mode classique, lot K5n, *Castle of Mystery* q. 10) — le saut, à son seul point de
     * passage : 2d6 désignent la case d'arrivée (`regles.portes_teleportation`) ; la figure qui l'occupe perd 1 point de
     * Corps ; le héros se pose là, ou sur la case libre la plus proche, sa marche s'arrête, et la salle d'arrivée se révèle.
     * Rend `{total, des, arrivee}`, ou `null` si la table ne connaît pas ce total.
     *
     * @return array{total: int, des: list<int>, arrivee: array{x: int, y: int}}|null
     */
    private function teleporterParPorte(Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat): ?array
    {
        $tablePortes = (array) data_get($quete->documentConstruit(), 'regles.portes_teleportation', []);
        $des = [$this->des->d6(), $this->des->d6()];
        $total = array_sum($des);
        $cible = $tablePortes[(string) $total] ?? null;
        if (! is_array($cible) || ! isset($cible['x'], $cible['y'])) {
            return null;
        }
        $tx = (int) $cible['x'];
        $ty = (int) $cible['y'];
        $monstreOcc = $quete->instancesMonstres()->where('etat', 'actif')->where('position_x', $tx)->where('position_y', $ty)->first();
        if ($monstreOcc !== null) {
            $this->degats->infligerAMonstre($monstreOcc, 1, MoteurDegats::SOURCE_PIEGE, [], $personnage);
        }
        $herosOcc = $quete->etatsPersonnages()->where('personnage_id', '!=', $personnage->id)->where('tombe', false)->where('position_x', $tx)->where('position_y', $ty)->first();
        if ($herosOcc !== null && $herosOcc->personnage !== null) {
            $this->degats->infligerAHeros($herosOcc->personnage, 1, MoteurDegats::SOURCE_PIEGE);
        }
        $place = CaseLibre::iciOuProche($this->grille($quete, exceptPersonnageId: (int) $personnage->id), $tx, $ty) ?? ['x' => $tx, 'y' => $ty];
        $etat->update(['position_x' => $place['x'], 'position_y' => $place['y'], 'deplacement_restant' => 0]);
        $this->revelerSalleEn($quete, $place['x'], $place['y'], $personnage);

        return ['total' => $total, 'des' => $des, 'arrivee' => $place];
    }

    /**
     * PORTE DE PIERRE (Against the Ogre Horde p. 4, lot B) : « a hero rolls
     * their base Attack dice. If the roll result includes two skulls, the
     * heavy stone door swings open. Once […] opened, it remains open for the
     * remainder of the quest. » « the wizard rolls 1 Attack die, and
     * therefore cannot open a stone doorway. »
     *
     * ⚠ « base Attack dice » = `personnage->des_attaque`, la valeur à MAINS
     * NUES de la classe (`ClasseHerosSeeder`) — JAMAIS l'arme en main, à la
     * différence de `frapper()`. `MenuMoteur::generer()` n'offre déjà
     * l'option qu'à qui atteint `MoteurPortes::DES_MINIMUM_PORTE_PIERRE` dés ;
     * le contrôle ici est la même garde, côté résolveur (« le menu n'offre
     * pas ce que le résolveur refuse », et l'inverse tient aussi).
     *
     * Un échec NE DÉTRUIT rien et ne pose aucune condition : la porte reste
     * simplement fermée, retentable à un tour suivant — le livret ne décrit
     * aucune pénalité d'échec, à la différence d'un désamorçage raté.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreForcerPortePierre(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $cible = $quete->carte === null ? null : $this->porteDesignee($option,
            $this->portes->portesDePierreAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y));

        if ($cible === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucune porte de pierre adjacente à forcer.']);
        }

        $x = (int) $cible['porte']['x'];
        $y = (int) $cible['porte']['y'];
        $cote = (string) ($cible['porte']['cote'] ?? 'e');

        $desBase = (int) $personnage->des_attaque;

        if ($desBase < MoteurPortes::DES_MINIMUM_PORTE_PIERRE) {
            throw ValidationException::withMessages([
                'option_id' => 'Il faut au moins '.MoteurPortes::DES_MINIMUM_PORTE_PIERRE." dés d'attaque de base pour forcer une porte de pierre.",
            ]);
        }

        $faces = $this->des->desCombat($desBase);
        $cranes = count(array_filter($faces, fn (FaceDeCombat $f) => $f->estCrane()));
        $reussi = $cranes >= 2;

        if ($reussi) {
            $this->portes->ouvrir($groupe, $quete->carte, $cible['index'], 'porte_pierre_forcee', $acteur);
            // NOTE DE QUÊTE (D3) : un héros qui ouvre une porte par la force l'ouvre aussi (lot K5a).
            app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::OUVERTURE_PORTE, ['porte' => (int) $cible['index']], $personnage);

            // Comme toute ouverture de porte : la salle derrière se révèle
            // (monstres compris), jamais en attendant qu'un héros y entre.
            foreach ($this->sallesAdjacentesPorte($quete, $cible['porte']) as $salleAdjacente) {
                $this->revelerSalle($groupe, $quete, $salleAdjacente, $personnage);
            }
        }

        $payload = [
            'type' => 'forcer_porte_pierre',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'porte' => ['x' => $x, 'y' => $y, 'cote' => $cote],
            'des_lances' => $desBase,
            'faces' => array_map(fn (FaceDeCombat $f) => $f->value, $faces),
            'cranes' => $cranes,
            'reussi' => $reussi,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * PORTE À CONDITION (Kellar's Keep, F4543 p. 19 note A, p. 25 note D) : le héros au contact lance DEUX dés rouges (UN seul
     * pour le Nain quand la condition le dit), et la porte s'ouvre si le total remplit la condition du verrou — lue SUR LA
     * PORTE (`MoteurPortes::franchit()`, `valeurDeComparaison()`, `desPourHeros()`), jamais dans une table. Ouvrir est une
     * interaction libre ; un jet raté ferme le tour (`$finTourPorteForcee`), « their turn ends ».
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreForcerPorte(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
        string $verrou,
    ): array {
        // UN geste pour la porte à condition ET la grille de fer (`$verrou` = `MoteurPortes::VERROU_*`) : seules changent la liste
        // des portes offertes et la cause journalisée. Le jet, la comparaison et la fin de tour ne se copient pas.
        $grille = $verrou === MoteurPortes::VERROU_GRILLE;
        $cible = null;

        if ($quete->carte !== null) {
            $adjacentes = $grille
                ? $this->portes->portesGrilleAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y)
                : $this->portes->portesConditionAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y);
            $cible = $this->porteDesignee($option, $adjacentes);
        }

        if ($cible === null) {
            throw ValidationException::withMessages(['option_id' => $grille
                ? 'Aucune grille de fer adjacente à forcer.'
                : 'Aucune porte à condition adjacente à forcer.']);
        }

        $x = (int) $cible['porte']['x'];
        $y = (int) $cible['porte']['y'];
        $cote = (string) ($cible['porte']['cote'] ?? 'e');
        $verrou = (array) $cible['porte']['verrou'];

        $des = MoteurPortes::desPourHeros($verrou, $personnage);
        $faces = [];

        for ($i = 0; $i < $des; $i++) {
            $faces[] = $this->des->d6(); // un dé ROUGE : le d6 brut (`DeRouge`), jamais une face de combat
        }

        $total = array_sum($faces);
        $valeur = MoteurPortes::valeurDeComparaison($verrou, $personnage);
        $reussi = MoteurPortes::franchit($verrou, $total, $valeur);

        if ($reussi) {
            $this->portes->ouvrir($groupe, $quete->carte, $cible['index'], $grille ? 'force_grille' : 'porte_condition', $acteur);
            // NOTE DE QUÊTE (D3) : un héros qui ouvre une porte par la force l'ouvre aussi (lot K5a).
            app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::OUVERTURE_PORTE, ['porte' => (int) $cible['index']], $personnage);

            // Comme toute ouverture de porte : la salle derrière se révèle, jamais en attendant qu'un héros y entre.
            foreach ($this->sallesAdjacentesPorte($quete, $cible['porte']) as $salleAdjacente) {
                $this->revelerSalle($groupe, $quete, $salleAdjacente, $personnage);
            }
        } else {
            $this->finTourPorteForcee = true;
        }

        $payload = [
            'type' => 'forcer_porte_condition',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'porte' => ['x' => $x, 'y' => $y, 'cote' => $cote],
            'verrou' => $verrou['libelle'] ?? null,
            'attribut' => $verrou['attribut'],
            'comparaison' => $verrou['comparaison'],
            'valeur' => $valeur,
            'faces' => $faces,
            'total' => $total,
            'reussi' => $reussi,
        ];

        // La grille de fer dit son propre geste (`forcer_grille`) : même payload, type distinct — le menu, le fil et la manette le lisent.
        if ($grille) {
            $payload = ['type' => 'forcer_grille'] + $payload;
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * BÉNÉDICTION DE L'ORACLE, option (a) (First Light, FL-Q p. 6) :
     * « ask Zargon to reveal a room behind a closed adjacent door » — SANS
     * l'ouvrir. Même porte que `resoudreOuvrirPorte()` ci-dessus (close OU
     * verrouillée, peu importe : l'Oracle ne force rien, il montre), mais
     * `$this->portes->ouvrir()` n'est JAMAIS appelé — c'est tout l'écart avec
     * une ouverture réelle. `revelerDerriere()`/`sallesAdjacentesPorte()` sont
     * le même point de passage que toute autre révélation de salle (doc
     * « every door-opening path reveals the room »), même si ici aucune porte
     * ne change d'état.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreOracleSalle(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        if (! $this->oracle->benedictionDisponible($personnage)) {
            throw ValidationException::withMessages(['option_id' => "La Bénédiction de l'Oracle n'est plus disponible."]);
        }

        $cible = $quete->carte === null ? null : $this->porteDesignee($option,
            $this->portes->portesFermeesAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y));

        if ($cible === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucune porte fermée adjacente à cette position.']);
        }

        $x = (int) $cible['porte']['x'];
        $y = (int) $cible['porte']['y'];
        $cote = (string) ($cible['porte']['cote'] ?? 'e');

        $avant = $quete->sallesDecouvertes();

        foreach ($this->sallesAdjacentesPorte($quete, $cible['porte']) as $salleAdjacente) {
            $this->revelerSalle($groupe, $quete, $salleAdjacente, $personnage);
        }

        $sallesRevelees = array_values(array_diff($quete->fresh()->sallesDecouvertes(), $avant));

        $this->oracle->consommerBenediction($personnage);

        $payload = [
            'type' => 'oracle_salle',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'porte' => ['x' => $x, 'y' => $y, 'cote' => $cote],
            'salles_revelees' => $sallesRevelees,
            'benediction_oracle' => false,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * SOURIS FAMILIÈRE (The Crypt of Perpetual Darkness, G1798 p. 9 note B ; quête 5 p. 15 note C) — « release the mouse
     * in front of any closed door … to receive a telepathic message about what monsters and furniture lie behind the
     * door (if any). When the mouse is used once in this way, it scurries off. »
     *
     * LE PRÉCÉDENT est la Bénédiction de l'Oracle (`resoudreOracleSalle()`) : la porte reste close, la salle derrière se
     * découvre. UNE différence, écrite : l'Oracle passe par `revelerSalle()`, qui RÉVEILLE les monstres dormants ; la
     * souris ne réveille personne — elle marque la salle découverte, et rien d'autre. Un dormant reste dormant, une
     * embuscade reste cachée, un crâne reste à son regard. Le message nomme ce qui s'y trouve (monstres, meubles), lu
     * AVANT de découvrir.
     *
     * La charge est dépensée ici, une fois ; la souris se brise à zéro (`MoteurCharges::detruireSiEpuise()`, journalisé).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreLacherSouris(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $ligne = app(Equipement::class)->ligneSouris($personnage);

        if ($ligne === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucune souris familière utilisable.']);
        }

        $cible = $quete->carte === null ? null : $this->porteDesignee($option,
            $this->portes->portesFermeesAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y));

        if ($cible === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucune porte fermée adjacente à cette position.']);
        }

        $x = (int) $cible['porte']['x'];
        $y = (int) $cible['porte']['y'];
        $cote = (string) ($cible['porte']['cote'] ?? 'e');
        $salles = (array) data_get($quete->carte?->grille, 'salles', []);
        $avant = $quete->sallesDecouvertes();
        // Le message ne parle que de la salle DERRIÈRE la porte : celle où se tient le héros n'entre pas dans le compte.
        $salleDuHeros = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);

        $sallesRevelees = [];
        $monstres = [];
        $meubles = [];

        foreach ($this->sallesAdjacentesPorte($quete, $cible['porte']) as $salle) {
            if ($salle !== $salleDuHeros) {
                // Ce qui s'y trouve, lu AVANT de découvrir — même si la salle est déjà connue : c'est une information.
                foreach (InstanceMonstre::query()->where('quete_id', $quete->id)->where('etat', '!=', 'vaincu')
                    ->whereNotNull('position_x')->with('monstre')->get() as $instance) {
                    if (Salles::indexDe($salles, (int) $instance->position_x, (int) $instance->position_y) === $salle) {
                        $monstres[] = $instance->nomAffiche();
                    }
                }

                foreach ((array) ($quete->carte?->grille['mobilier'] ?? []) as $meuble) {
                    if (Salles::indexDe($salles, (int) ($meuble['x'] ?? -1), (int) ($meuble['y'] ?? -1)) === $salle) {
                        $meubles[] = (string) (Mobilier::find((int) ($meuble['mobilier_id'] ?? 0))?->nom ?? 'un meuble');
                    }
                }
            }

            // Découvrir SANS réveiller : pas de `revelerSalle()`. C'est toute la différence avec l'Oracle.
            if (! in_array($salle, $avant, true)) {
                $quete->marquerSalleDecouverte($salle);
                $sallesRevelees[] = $salle;
            }
        }

        $this->charges->consommer($ligne, true);

        $payload = [
            'type' => 'lacher_souris',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'porte' => ['x' => $x, 'y' => $y, 'cote' => $cote],
            'salles_revelees' => $sallesRevelees,
            'monstres' => $monstres,
            'meubles' => $meubles,
            'souris_epuisee' => $this->charges->restantes($ligne) === 0,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);
        $this->charges->detruireSiEpuise($ligne);

        return $payload;
    }

    /**
     * Génie, second mode : « ouvre une porte AU CHOIX » (Kellar's Keep p. 28-29).
     *
     * Aucune adjacence requise — c'est tout l'intérêt : ouvrir à distance une
     * porte que des figures bloquent, ou dégager un passage sans traverser la
     * salle. Aucune clé non plus : le génie force le verrou. Comme toute
     * ouverture, la salle derrière se révèle (monstres compris).
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function sortOuvrePorte(Quete $quete, Sort $sort, array $option): array
    {
        $x = (int) data_get($option, 'parametres.porte.x', -1);
        $y = (int) data_get($option, 'parametres.porte.y', -1);
        $cote = (string) data_get($option, 'parametres.porte.cote', 'e');

        $index = null;
        foreach ((array) data_get($quete->carte?->grille, 'portes', []) as $i => $porte) {
            if ((int) $porte['x'] === $x && (int) $porte['y'] === $y
                && (string) ($porte['cote'] ?? 'e') === $cote) {
                $index = $i;
                break;
            }
        }

        if ($index === null || $quete->carte === null) {
            throw ValidationException::withMessages(['option_id' => 'Cette porte n\'existe pas sur la carte.']);
        }

        $porte = (array) data_get($quete->carte->grille, "portes.{$index}");
        $this->portes->ouvrir($quete->groupe, $quete->carte, $index, 'sort', ['type' => 'sort', 'nom' => $sort->nom]);

        foreach ($this->sallesAdjacentesPorte($quete, $porte) as $salleAdjacente) {
            $this->revelerSalle($quete->groupe, $quete, $salleAdjacente);
        }

        return [
            'mode' => 'ouvre_porte',
            'porte' => ['x' => $x, 'y' => $y, 'cote' => $cote],
        ];
    }

    /**
     * Wall of Stone, DEUX cases (décision de René, 2026-10-05 — « covers 2
     * squares not occupied by figures »). La paire vient de l'entrée CHOISIE,
     * que `resoudreSort()` a déjà retrouvée dans les options fraîches : le
     * menu est la liste blanche, le résolveur ne pose que ce qu'il a offert.
     * Rebâtit sur le mobilier ATTAQUABLE déjà construit (chantier 2026-10-04) :
     * `poserMurMagique()` se contente d'ajouter l'entrée, `FabriqueGrille::pour()`
     * — la SEULE boucle de mobilier — s'occupe du blocage, et
     * `attaquablesAdjacents()`/`infligerDegats()` du combat, SANS rien écrire
     * de neuf pour l'un ou l'autre. Le même point de passage
     * (`MoteurMobilier::poserMurMagique()`) sera appelé par les sorts de Dread
     * de la vague 2 (*Wall of Ice*, *Wall of Flame*) — nommé pour ça dans le
     * brief, pas pour ce seul sort.
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function poserMurMagiqueSort(Quete $quete, Sort $sort, array $option): array
    {
        $cases = array_values((array) data_get($option, 'parametres.cases', []));
        $nomMur = (string) data_get($sort->effet, 'pose_mur_magique', '');

        if ($quete->carte === null || $nomMur === '' || count($cases) !== 2) {
            throw ValidationException::withMessages(['option_id' => 'Mur magique : carte, nom de mobilier ou paire de cases manquant.']);
        }

        $resultat = $this->mobilier->poserMurMagique($quete->carte, $cases, $nomMur);

        return [
            'mode' => 'pose_mur_magique',
            'mur_magique' => true,
            'cases' => $cases,
            'mobilier' => $resultat,
        ];
    }

    /**
     * PONT DE GLACE (*Ice Bridge*, lot 4 du plan parchemins-glace, 2026-11-13) — « a permanent bridge of Magic Ice tiles that
     * enables heroes to cross over any pit, trap, chasm, crevasse, or icy square ». L'élément est celui de l'entrée CHOISIE,
     * que `resoudreSort()`/`resoudreParchemin()` ont déjà retrouvée dans les options fraîches (`entreeChoisie()`).
     *
     * Revalidé ICI contre le juge du menu (`MoteurSorts::elementPontableChoisi()`) : l'état de la quête a pu bouger depuis
     * le menu (un piège déclenché, une figure entrée sur la case). Un élément qui n'est plus pontable est refusé — jamais
     * posé à l'aveugle. La tuile est celle du sort (`pose_pont`, « Glace magique ») ; l'écriture est `MoteurTerrain::poserPont()`,
     * le seul point d'écriture de terrain en pleine quête.
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function poserPontSort(Quete $quete, Personnage $lanceur, EtatPersonnageQuete $etat, Sort $sort, array $option): array
    {
        $cases = array_values((array) data_get($option, 'parametres.cases', []));
        $tuile = (string) data_get($sort->effet, 'pose_pont', '');

        if ($quete->carte === null || $tuile === '' || $cases === []) {
            throw ValidationException::withMessages(['option_id' => 'Pont de Glace : carte, tuile ou cases manquantes.']);
        }

        $element = $this->sorts->elementPontableChoisi($quete, $lanceur, $etat, $cases);

        if ($element === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Pont de Glace : cet élément ne peut plus être couvert (il n\'est plus connu, pontable, libre, ou à portée de vue).',
            ]);
        }

        app(MoteurTerrain::class)->poserPont($quete->carte, $element['cases'], $tuile);

        return [
            'mode' => 'pose_pont',
            'pont' => true,
            'cases' => $element['cases'],
            'element' => ['nature' => $element['nature'], 'nom' => $element['nom']],
        ];
    }

    /**
     * CLAIRVOYANCE (Spells of Detection, 2026-10-06) — « You may ask Zargon to
     * lay out the contents of one room anywhere on the board. If the room is
     * empty, you may not try again. Discard after use. »
     *
     * Ne montre QUE la salle choisie, parmi celles que
     * `MoteurSorts::entreesVisionSalle()` a offertes (salles non découvertes) :
     * ses monstres, par nom, et le NOMBRE de ses pièges — le reste de la carte
     * ne sort pas d'ici. Aucune écriture sur le brouillard ni sur
     * `salles_decouvertes` : c'est une information, pas une exploration. Le
     * résultat part au journal (`resoudreSort()` journalise le payload) et sur
     * la table (`SceneDeTable::sort()`, scène « vision à distance »).
     *
     * « If the room is empty, you may not try again » : une salle vide consomme
     * le sort comme une salle pleine (« Discard after use », une fois par quête,
     * S5) — aucune seconde salle dans le même lancer, rien à relancer.
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function visionSalleSort(Quete $quete, Sort $sort, array $option): array
    {
        $index = (int) data_get($option, 'parametres.salle', -1);
        $salles = (array) data_get($quete->carte?->grille, 'salles', []);

        if (! array_key_exists($index, $salles) || in_array($index, $quete->sallesDecouvertes(), true)) {
            throw ValidationException::withMessages([
                'option_id' => 'Clairvoyance : cette salle n\'est pas une salle que le groupe ignore encore.',
            ]);
        }

        $monstres = InstanceMonstre::query()
            ->where('quete_id', $quete->id)
            ->where('etat', '!=', 'vaincu')
            ->whereNotNull('position_x')
            ->with('monstre')
            ->get()
            ->filter(fn (InstanceMonstre $m) => Salles::indexDe($salles, (int) $m->position_x, (int) $m->position_y) === $index)
            ->map(fn (InstanceMonstre $m) => $m->nomAffiche())
            ->values()
            ->all();

        $pieges = collect($quete->carte?->grille['pieges'] ?? [])
            ->filter(fn ($p) => Salles::indexDe($salles, (int) ($p['x'] ?? -1), (int) ($p['y'] ?? -1)) === $index)
            ->count();

        $vide = $monstres === [] && $pieges === 0;

        $parties = [];

        if ($monstres !== []) {
            $parties[] = count($monstres).' monstre'.(count($monstres) > 1 ? 's' : '').' ('.implode(', ', $monstres).')';
        }

        if ($pieges > 0) {
            $parties[] = $pieges.' piège'.($pieges > 1 ? 's' : '');
        }

        return [
            'mode' => 'vision_salle',
            'salle' => $index,
            'vide' => $vide,
            'monstres' => $monstres,
            'pieges' => $pieges,
            'texte' => $vide ? 'La salle est vide.' : 'La salle renferme : '.implode(' ; ', $parties).'.',
        ];
    }

    /**
     * UNLEARN (Spells of Protection, 2026-10-08) — « pick one spell caster and
     * force them to discard one spell card at random. The spell is removed from
     * play for the duration of the Quest. »
     *
     * Tire UN sort parmi ceux que la cible peut encore perdre (répertoire du
     * Sorcier, ou sorts connus du héros, moins ce que la quête a déjà oublié),
     * puis l'inscrit dans `OubliSorts` — durable pour la quête, rien ne le
     * ramène au début de la suivante. Le texte part au journal et sur la table.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function oublierSortSort(Quete $quete, Sort $sort, array $option, array $parametres): array
    {
        $cible = $this->cibleSort($quete, $option, $parametres);

        if (($cible['type'] ?? null) === 'monstre') {
            /** @var InstanceMonstre $instance */
            $instance = $cible['monstre'];
            $nomCible = $instance->nomAffiche();
            $restants = app(MoteurDread::class)->sortsOubliables($instance, $quete);
            $cibleType = OubliSorts::CIBLE_INSTANCE;
            $cibleId = (int) $instance->id;
            $source = OubliSorts::SOURCE_DREAD;
        } else {
            $personnage = $cible['personnage'];
            $nomCible = (string) $personnage->nom;
            $restants = $this->sorts->sortsOubliablesHeros($personnage, $quete);
            $cibleType = OubliSorts::CIBLE_PERSONNAGE;
            $cibleId = (int) $personnage->id;
            $source = OubliSorts::SOURCE_SORT;
        }

        if ($restants === []) {
            throw ValidationException::withMessages([
                'option_id' => "{$nomCible} n'a plus aucun sort à oublier pour cette quête.",
            ]);
        }

        $nomOublie = $restants[$this->indiceAleatoire(count($restants))];
        app(OubliSorts::class)->oublier($quete, $cibleType, $cibleId, $source, $nomOublie);

        return [
            'mode' => 'oubli_sort',
            'cible' => ['nom' => $nomCible],
            'sort_oublie' => $nomOublie,
            'texte' => "{$nomCible} oublie « {$nomOublie} » pour le reste de la quête.",
        ];
    }

    /**
     * Indice UNIFORME dans [0, $n[, tiré au d6 PAR REJET — jamais `random_int()` :
     * la partie doit rester rejouable depuis le lanceur injecté (tests compris).
     * Chaque tirage forme un nombre en base 6 sur assez de chiffres pour couvrir
     * $n ; on rejette tout ce qui dépasse, donc aucun biais de modulo.
     */
    private function indiceAleatoire(int $n): int
    {
        return app(OubliSorts::class)->indiceAleatoire($this->des, $n);
    }

    /**
     * Actionner un LEVIER au contact (doc 14 §3.3) : bascule en `ouverte`
     * toute porte liée par verrou {type: levier, levier_id}. État persistant.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /**
     * Usage d'un objet de MATÉRIEL — les trois cartes officielles qui ne sont
     * ni une arme, ni une armure, ni une potion : eau bénite, chausse-trappes,
     * bombe fumigène (doc 16 §2.1bis).
     *
     * Toutes trois sont perdues à l'usage, comme une arme lancée : on réutilise
     * exactement le geste de `consommerArmeLancee()`, décrément puis suppression.
     *
     * ⚠ L'objet est relu depuis l'INVENTAIRE du héros, jamais depuis les
     * paramètres du menu : l'option porte l'identifiant de ligne, et c'est le
     * moteur qui décide de ce qu'elle contient.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres  choix du joueur (cible visée)
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /**
     * ARTEFACT ACTIVABLE — Poudre d'Invisibilité, Cape des Ombres, Sceptre de
     * Télékinésie (cartes officielles, doc 16 §9.2).
     *
     * Ces trois cartes n'ont demandé AUCUNE mécanique neuve : elles réunissent
     * ce qui existait déjà sur des SORTS. La poudre et la cape posent un buff de
     * déplacement que `MoteurSorts::traverseRoche()` / `franchitFigures()`
     * relisent sur l'objet source — ces lecteurs acceptent les buffs de
     * provenance `potion:` depuis toujours, c'est ce qui rendait le portage
     * possible. Le sceptre, lui, réunit `saute_tour` (Tempête) et la rupture par
     * points de Mind (Sommeil).
     *
     * ⚠ La CIBLE a déjà été validée contre la liste blanche de l'entrée par
     * l'appelant : on la résout ici, on ne la re-choisit pas.
     *
     * @param  array<string, mixed>  $effet
     * @return array<string, mixed>
     */
    /**
     * Le héros visé par un artefact, ou le porteur pour un objet `cible: soi`.
     *
     * ⚠ `$tombeAdmis` existe pour l'Élixir de Vie, seul artefact qui vise
     * précisément un héros À TERRE — partout ailleurs un héros tombé n'est pas
     * une cible légale.
     *
     * @param  array<string, mixed>  $effet
     * @return array{personnage: Personnage, etat: EtatPersonnageQuete}
     */
    private function cibleHerosArtefact(
        Quete $quete,
        Personnage $personnage,
        array $effet,
        int $cibleId,
        bool $tombeAdmis = false,
    ): array {
        $etat = $quete->etatsPersonnages()->where('personnage_id', $personnage->id)->first();

        if ((string) ($effet['cible'] ?? 'soi') !== MotsClesSort::CIBLE_SOI && $cibleId > 0) {
            $requete = $quete->etatsPersonnages()->where('personnage_id', $cibleId)->with('personnage');

            if (! $tombeAdmis) {
                $requete->where('tombe', false);
            }

            $etat = $requete->first();
        }

        if ($etat?->personnage === null) {
            throw ValidationException::withMessages([
                'parametres' => 'Ce héros ne peut pas recevoir cet artefact.',
            ]);
        }

        return ['personnage' => $etat->personnage, 'etat' => $etat];
    }

    private function resoudreArtefactActivable(
        Quete $quete,
        Personnage $personnage,
        Inventaire $ligne,
        array $effet,
        int $cibleId,
    ): array {
        $objet = $ligne->objet;

        // ---- Sceptre de Télékinésie : le monstre saute son tour, sauf s'il résiste
        if (! empty($effet['saute_tour'])) {
            $instance = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
                ->whereKey($cibleId)->with('monstre')->first();

            if ($instance === null) {
                throw ValidationException::withMessages([
                    'parametres' => 'Cible introuvable ou déjà vaincue pour cet artefact.',
                ]);
            }

            $this->sorts->poserConditionMonstre($instance, MoteurSorts::MONSTRE_SAUTE_TOUR);

            // « The spell can be resisted IMMEDIATELY by the monster rolling 1
            // red die for each of their Mind Points. If a 6 is rolled, it
            // resists. » — mot pour mot la rupture de Sommeil, d'où le même
            // lecteur plutôt qu'une seconde écriture de la même règle.
            // ⚠ La CLÉ `resistance` décide si ce jet existe (2026-10-09) : sa
            // valeur était ignorée et la rupture câblée en dur, si bien qu'un
            // Sceptre sans clé résistait quand même — une déclaration sans lecteur.
            $rupture = ($effet[MotsClesEquipement::RESISTANCE] ?? null) === MotsClesSort::RESISTANCE_RUPTURE_PAR_MIND
                ? $this->sorts->tenterRupture($instance, MoteurSorts::MONSTRE_SAUTE_TOUR)
                : ['faces' => [], 'rompu' => false];

            return [
                'cible' => ['type' => 'monstre', 'instance_id' => $instance->id, 'nom' => $instance->nomAffiche()],
                'des_rupture' => $rupture['faces'],
                'resiste' => $rupture['rompu'],
                'saute_tour' => ! $rupture['rompu'],
            ];
        }

        // ---- Élixir de Vie : les deux jauges au départ, et le héros se relève
        //
        // ⚠ « Brings a DEAD hero back to life » — notre moteur n'a pas de mort,
        // seulement `tombe`. On rend donc les deux jauges ET on remet le héros
        // debout, ce qui est la traduction la plus proche ; l'écart est nommé
        // dans le seeder plutôt que gommé.
        if (! empty($effet['restaure_jauges_depart'])) {
            $cible = $this->cibleHerosArtefact($quete, $personnage, $effet, $cibleId, tombeAdmis: true);
            $heros = $cible['personnage'];

            $heros->update(['pv_body' => $heros->pv_body_max, 'pv_mind' => $heros->pv_mind_max]);

            if (! empty($effet['releve']) && $cible['etat']->tombe) {
                $cible['etat']->update(['tombe' => false]);
            }

            return [
                'cible' => ['type' => 'heros', 'personnage_id' => $heros->id, 'nom' => $heros->nom],
                'pv_body_apres' => (int) $heros->fresh()->pv_body,
                'pv_mind_apres' => (int) $heros->fresh()->pv_mind,
                'releve' => ! empty($effet['releve']),
            ];
        }

        // ---- Anneau du Retour : tout le monde rentre à l'entrée
        //
        // « When invoked, this magical ring returns all heroes that the ring
        // wearer can see to the starting point of the quest. »
        //
        // ⚠ Le porteur SE VOIT lui-même — c'est la règle de ciblage des sorts
        // (LR p. 8, « including yourself »), et un anneau de fuite qui laisse
        // son porteur sur place n'aurait aucun sens.
        // ⚠ Les héros TOMBÉS partent aussi : la carte ne les excepte pas, et
        // ramener un compagnon à terre loin de la mêlée est exactement ce que
        // l'objet sert à faire.
        if (! empty($effet[MotsClesEquipement::RAMENE_HEROS_AU_DEPART])) {
            return $this->ramenerAuDepart($quete, $personnage);
        }

        // ---- Baguette d'Os : les squelettes de la salle changent de camp
        //
        // « This artifact enables any hero to control all skeletons in one room
        // for one turn. […] The hero can make the skeletons attack each other or
        // any other monsters in the room. »
        if (! empty($effet[MotsClesEquipement::CONTROLE_MONSTRES])) {
            return $this->commanderLesMonstres($quete, $personnage, $effet);
        }

        // ---- Fangwarden Armlet : un Raptor allié, joué par son joueur
        //
        // « Use this magical armlet to call forth a Raptor animal ally. » La
        // cadence (« once per quest ») est dépensée par l'appelant
        // (`consommerUsage()`, `effet.frequence`) ; la dormance et la case
        // d'arrivée vivent dans `AlliesInvoques`.
        if (! empty($effet[MotsClesEquipement::APPELLE_ALLIE])) {
            return app(AlliesInvoques::class)->appeler($quete->groupe, $quete, $personnage, $ligne, $effet);
        }

        // ---- Poudre / Cape : un MODE DE DÉPLACEMENT posé sur un héros
        $beneficiaire = $personnage;

        if ((string) ($effet['cible'] ?? 'soi') !== MotsClesSort::CIBLE_SOI && $cibleId > 0) {
            $etatCible = $quete->etatsPersonnages()->where('personnage_id', $cibleId)
                ->where('tombe', false)->with('personnage')->first();

            if ($etatCible?->personnage === null) {
                throw ValidationException::withMessages([
                    'parametres' => 'Ce héros ne peut pas recevoir cet artefact.',
                ]);
            }

            $beneficiaire = $etatCible->personnage;
        }

        // ⚠ L'exemplaire est mémorisé sur le buff pour les effets qui ne valent
        // qu'avec CETTE arme (Lame Fantôme, Longue épée de Fortune).
        $condition = $this->sorts->appliquerBuffPotion($beneficiaire, $objet, $ligne->id);

        return [
            'cible' => ['type' => 'heros', 'personnage_id' => $beneficiaire->id, 'nom' => $beneficiaire->nom],
            'condition' => $condition->nom,
            'source' => MoteurSorts::PREFIXE_SOURCE_POTION.$objet->nom,
        ];
    }

    /**
     * *Anneau du Retour* : tous les héros que le porteur voit repartent au point
     * de départ de la quête.
     *
     * ⚠ Un héros à la fois, chacun sur une grille reconstruite : `FabriqueGrille`
     * tient la SEULE boucle d'occupation du moteur, et se refaire un ensemble de
     * cases occupées ici en aurait été une seconde — celle qui oublie le
     * mobilier, ou les mercenaires, ou une figure à large emprise. Reconstruire
     * coûte quatre requêtes pour quatre héros, et rien ne peut diverger.
     *
     * ⚠ Un héros pour qui il ne reste aucune case d'entrée libre RESTE SUR
     * PLACE, et le compte rendu le dit. Le téléporter dans un mur, ou l'empiler
     * sur un compagnon, serait pire que de ne pas le ramener.
     *
     * @return array<string, mixed>
     */
    private function ramenerAuDepart(Quete $quete, Personnage $personnage): array
    {
        $spawns = array_values((array) data_get($quete->carte?->grille, 'spawn_heros', []));

        if ($spawns === []) {
            throw ValidationException::withMessages([
                'option_id' => "Cette quête n'a pas de point de départ où revenir.",
            ]);
        }

        $porteur = $quete->etatsPersonnages()->where('personnage_id', $personnage->id)->first();

        if ($porteur?->position_x === null) {
            throw ValidationException::withMessages(['option_id' => "Le porteur n'est pas sur la carte."]);
        }

        $vue = $this->grille($quete);

        $aRamener = $quete->etatsPersonnages()->with('personnage')->get()
            ->filter(fn (EtatPersonnageQuete $e) => $e->personnage !== null
                && $e->position_x !== null
                && ($e->personnage_id === $personnage->id || $vue->ligneDeVue(
                    (int) $porteur->position_x, (int) $porteur->position_y,
                    (int) $e->position_x, (int) $e->position_y, figuresBloquent: true,
                )));

        $ramenes = [];
        $restes = [];

        foreach ($aRamener as $etatHeros) {
            // La grille EXCLUT le héros qu'on déplace : sans cela il se
            // bloquerait lui-même s'il se tenait déjà sur une case d'entrée.
            $plateau = $this->grille($quete, exceptPersonnageId: (int) $etatHeros->personnage_id);
            $place = null;

            foreach ($spawns as $case) {
                if ($plateau->estTraversable((int) $case['x'], (int) $case['y'])) {
                    $place = $case;
                    break;
                }
            }

            if ($place === null) {
                $restes[] = $etatHeros->personnage?->nom;

                continue;
            }

            $etatHeros->update([
                'position_x' => (int) $place['x'],
                'position_y' => (int) $place['y'],
                // Le retour ne rend pas le mouvement du tour : on est ramené,
                // on ne court pas.
                'deplacement_restant' => 0,
                'a_deplace' => true,
            ]);

            $ramenes[] = [
                'personnage_id' => (int) $etatHeros->personnage_id,
                'nom' => $etatHeros->personnage?->nom,
                'vers' => ['x' => (int) $place['x'], 'y' => (int) $place['y']],
            ];
        }

        return ['ramenes' => $ramenes, 'restes_sur_place' => array_values(array_filter($restes))];
    }

    /**
     * *Baguette d'Os* : les créatures d'une famille présentes dans la salle du
     * héros passent DE SON CÔTÉ, le temps d'un tour.
     *
     * « This artifact enables any hero to control all skeletons in one room for
     * one turn. They can move them and make them attack during this turn. »
     *
     * ⚠ Elles deviennent des ALLIÉS, pas une salve : la baguette ne désigne
     * aucune cible. Elles jouent une à une à la fin du tour de leur nouveau
     * maître (`phaseSbiresControles()`), dans l'ordre d'initiative des monstres
     * — le même `orderBy('id')` que la phase de Zargon, pour qu'un squelette
     * enrôlé garde la place qu'il aurait eue. C'est l'arbitrage de René
     * (2026-09-04), et il vaut mieux que la version précédente : elle envoyait
     * tout le monde sur UNE cible désignée, ce que la carte ne dit pas.
     *
     * ⚠ Aucun déplacement, aucune frappe ICI. Le héros a encore son tour à
     * finir — il peut bouger après avoir agi (E1), et ses nouveaux alliés
     * doivent le suivre, pas le précéder.
     *
     * @param  array<string, mixed>  $effet
     * @return array<string, mixed>
     */
    private function commanderLesMonstres(Quete $quete, Personnage $personnage, array $effet): array
    {
        $nomBase = (string) data_get($effet, MotsClesEquipement::CONTROLE_MONSTRES.'.nom_base', '');

        $porteur = $quete->etatsPersonnages()->where('personnage_id', $personnage->id)->first();
        $salles = (array) data_get($quete->carte?->grille, 'salles', []);
        $salle = $porteur?->position_x === null
            ? null
            : Salles::indexDe($salles, (int) $porteur->position_x, (int) $porteur->position_y);

        $troupe = $salle === null
            ? collect()
            : $this->monstresDeLaSalle($quete, $salles, $salle)
                ->filter(fn (InstanceMonstre $i) => mb_strtolower((string) $i->monstre?->nom_base) === mb_strtolower($nomBase));

        if ($troupe->isEmpty()) {
            throw ValidationException::withMessages([
                'option_id' => 'Aucune créature à commander dans cette salle.',
            ]);
        }

        foreach ($troupe as $sbire) {
            $sbire->update(['controle_par' => (int) $personnage->id, 'controle_agi' => false]);
        }

        return [
            'controles' => $troupe->map(fn (InstanceMonstre $i) => [
                'instance_id' => (int) $i->id,
                'nom' => $i->nomAffiche(),
                'nom_base' => $i->monstre?->nom_base,
            ])->values()->all(),
        ];
    }

    /**
     * Le tour de ce héros vient-il de se terminer ? Alors ses sbires jouent.
     *
     * ⚠ La condition est `a_joue`, et non « il a agi » : la *Baguette d'Os*
     * coûte l'action, mais son porteur garde son déplacement (E1). Faire jouer
     * les squelettes à l'instant de l'incantation les enverrait devant un héros
     * qui n'a pas encore bougé — la carte dit « à la suite du tour ».
     *
     * @return array{actions: list<array<string, mixed>>}|null
     */
    private function sbiresApresLeTour(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
    ): ?array {
        if (! $etat->fresh()?->a_joue) {
            return null;
        }

        $sbires = $this->phaseSbiresControles($groupe, $quete, $personnage);

        return $sbires['actions'] === [] ? null : $sbires;
    }

    /**
     * Les sbires enrôlés par ce héros jouent, un à un, à la suite de son tour.
     *
     * Chacun rejoint le monstre ennemi le plus proche et le frappe — le script
     * des mercenaires, en plus court : un squelette est une figure 1×1 de mêlée,
     * sans portée ni capacité tactique. La marche et le coup passent par
     * `frapperEntreMonstres()`, écrit pour la baguette et déjà éprouvé.
     *
     * ⚠ Un sbire n'attaque JAMAIS un autre sbire : ils sont du même camp ce
     * tour-ci. ⚠ Les monstres visent les HÉROS et les ALLIÉS recrutés depuis
     * le 2026-10-04 (`alliesCiblables()`) — mais pas un sbire enrôlé : c'est
     * un monstre du catalogue, qu'aucune règle ne range parmi les alliés.
     *
     * ⚠ `controle_agi` est posé même quand le sbire n'a rien pu faire : la
     * marque dit « ce round est joué », pas « ce coup a porté ».
     *
     * @return array{actions: list<array<string, mixed>>}
     */
    private function phaseSbiresControles(Groupe $groupe, Quete $quete, Personnage $personnage): array
    {
        $actions = [];

        $sbires = $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('controle_par', $personnage->id)
            ->where('controle_agi', false)
            ->whereNotNull('position_x')
            ->with('monstre')
            ->orderBy('id')   // l'initiative des monstres, celle de `phaseMonstres()`
            ->get();

        foreach ($sbires as $sbire) {
            $sbire->update(['controle_agi' => true]);

            $ennemis = $quete->instancesMonstres()
                ->where('etat', 'actif')->where('revele', true)
                ->whereNull('controle_par')
                ->whereNotNull('position_x')
                ->with('monstre')
                ->get();

            if ($ennemis->isEmpty()) {
                break; // plus personne à combattre
            }

            $cible = $ennemis
                ->sortBy(fn (InstanceMonstre $e) => abs((int) $e->position_x - (int) $sbire->position_x)
                    + abs((int) $e->position_y - (int) $sbire->position_y))
                ->first();

            $action = [
                'type' => 'sbire_controle',
                'maitre' => $personnage->nom,
                ...$this->frapperEntreMonstres($quete, $sbire, $cible),
                'cible' => ['instance_id' => (int) $cible->id, 'nom' => $cible->nomAffiche()],
            ];

            Journal::ajouter($groupe, 'combat', $action, [
                'type' => 'allie', 'id' => (int) $sbire->id, 'nom' => $sbire->nomAffiche(),
            ]);

            $actions[] = $action;
        }

        return ['actions' => $actions];
    }

    /**
     * Rend leur liberté aux sbires enrôlés — appelé à l'ouverture du round.
     *
     * ⚠ C'est ICI que le « for one turn » de la carte se termine, et nulle part
     * ailleurs : tant que `controle_par` tient, `phaseMonstres()` saute la
     * créature. L'oublier la sortirait du jeu pour de bon.
     */
    private function libererSbiresControles(Quete $quete): void
    {
        $quete->instancesMonstres()
            ->whereNotNull('controle_par')
            ->update(['controle_par' => null, 'controle_agi' => false]);
    }

    /**
     * Un monstre commandé marche vers un autre et le frappe.
     *
     * Le déplacement passe par le MÊME chercheur de chemin que la charge de
     * Dread (`MoteurDread::cheminVersCaseAdjacente()`), et le coup par le même
     * `Engine\Combat` que tout le reste : ce n'est pas une règle de plus, c'est
     * une créature qui joue son tour contre un autre camp.
     *
     * @return array<string, mixed>
     */
    private function frapperEntreMonstres(Quete $quete, InstanceMonstre $sbire, InstanceMonstre $cible): array
    {
        // Contact par TOUTE l'emprise de la cible (un 4×4 se frappe depuis chacune de ses cases).
        $contact = $cible->touche((int) $sbire->position_x, (int) $sbire->position_y);

        if (! $contact) {
            // Le plus court chemin vers une case libre au contact de N'IMPORTE quelle case de la cible.
            $plateau = $this->grille($quete, exceptInstanceId: (int) $sbire->id);
            $chemin = null;

            foreach ($cible->cases() as $but) {
                $essai = $this->dread->cheminVersCaseAdjacente(
                    $plateau,
                    (int) $sbire->position_x, (int) $sbire->position_y,
                    $but['x'], $but['y'],
                );

                if ($essai !== null && ($chemin === null || count($essai) < count($chemin))) {
                    $chemin = $essai;
                }
            }

            $pas = (int) ($sbire->monstre?->deplacement ?? 0);

            if ($chemin !== null && $chemin !== [] && $pas > 0) {
                $arrivee = $chemin[min(count($chemin), $pas) - 1];
                $sbire->update(['position_x' => $arrivee['x'], 'position_y' => $arrivee['y']]);

                $contact = $cible->touche((int) $arrivee['x'], (int) $arrivee['y']);
            }
        }

        if (! $contact) {
            return [
                'instance_id' => (int) $sbire->id,
                'nom' => $sbire->nomAffiche(),
                'approche' => ['x' => (int) $sbire->position_x, 'y' => (int) $sbire->position_y],
                'attaque' => false,
            ];
        }

        return $this->coupEntreMonstres($sbire, $cible);
    }

    /**
     * LE COUP d'un monstre sur un autre — le sbire commandé (`frapperEntreMonstres()`) et, en Monster vs Monster
     * (lot A9c), la figure qu'un joueur dirige (`frapperMonstreArene()`). Dés d'attaque contre dés de défense de
     * monstre, puis la mort par son seul point de passage.
     *
     * @return array<string, mixed>
     */
    private function coupEntreMonstres(InstanceMonstre $sbire, InstanceMonstre $cible, ?int $desAttaque = null): array
    {
        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: $desAttaque ?? $sbire->attaqueEffective(),
            desDefense: $cible->defenseEffective(),
            typeDefenseur: TypeFigurine::Monstre,
            pvBodyDefenseur: (int) $cible->pv_body,
        );

        // UNIQUE point de passage de la mort d'un monstre — un monstre à
        // PHASES n'y meurt pas, il adopte la forme suivante.
        $resultatMort = $this->degats->infligerAMonstre(
            $cible, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_MONSTRE_SUR_MONSTRE,
            ['sbire' => $sbire->nomAffiche()],
        );

        // Se faire frapper réveille, quel que soit le camp du frappeur.
        $this->sorts->retirerConditionMonstre($cible, MoteurSorts::MONSTRE_ENDORMI);

        return [
            'instance_id' => (int) $sbire->id,
            'nom' => $sbire->nomAffiche(),
            'attaque' => true,
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $resultat->degats,
            'pv_body_apres' => $resultatMort['pv_body'],
            'cible_vaincue' => $resultatMort['vaincu'],
            'changement_phase' => $resultatMort['changement_phase'],
            'reaction_monstre' => $resultatMort['reaction'],
            'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
        ];
    }

    /**
     * *Bâton Ancien* : le sort repart chez son lanceur, et toute la salle
     * encaisse — « The spellcaster and all other monsters in the same room
     * suffer the full effects of the spell. »
     *
     * ⚠ Les trois natures de sort de Dread sont couvertes, chacune par le
     * chemin que le moteur emploie déjà pour elle : les dés de dégâts par
     * `Engine\Combat`, Frayeur et Sommeil par les conditions de monstre, et le
     * Commandement en faisant frapper chaque envoûté sur son plus proche
     * congénère — exactement ce que la version « héros » du sort produit, et ce
     * que la *Baguette d'Os* venait de rendre possible.
     *
     * ⚠ *Commandé* n'a pas de condition de monstre, et lui en inventer une
     * aurait été une clé décorative de plus. Le sort est donc joué
     * IMMÉDIATEMENT plutôt que posé : c'est la seule des trois qui n'attend pas
     * le tour de sa victime.
     *
     * @param  array<string, mixed>  $contexte
     * @return array<string, mixed>
     */
    public function subirRefletDeSort(Quete $quete, InstanceMonstre $lanceur, array $contexte): array
    {
        $salles = (array) data_get($quete->carte?->grille, 'salles', []);
        $salle = $lanceur->position_x === null
            ? null
            : Salles::indexDe($salles, (int) $lanceur->position_x, (int) $lanceur->position_y);

        // Un lanceur hors salle (couloir) n'entraîne que lui-même : la carte
        // parle de « la même salle », et un couloir n'en est pas une.
        $touches = $salle === null
            ? collect([$lanceur])
            : $this->monstresDeLaSalle($quete, $salles, $salle);

        $desDegats = (int) ($contexte['des_degats'] ?? 0);
        $condition = (string) ($contexte['condition'] ?? '');
        $effets = [];

        foreach ($touches as $victime) {
            if ($desDegats > 0) {
                $resultat = (new Combat($this->des))->resoudreAttaque(
                    desAttaque: $desDegats,
                    desDefense: $victime->defenseEffective(),
                    typeDefenseur: TypeFigurine::Monstre,
                    pvBodyDefenseur: (int) $victime->pv_body,
                );

                // UNIQUE point de passage de la mort d'un monstre — un
                // monstre à PHASES n'y meurt pas, il adopte la forme suivante.
                $resultatMort = $this->degats->infligerAMonstre(
                    $victime, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_MONSTRE_SUR_MONSTRE,
                    ['reflet' => 'Bâton Ancien', 'lanceur' => $lanceur->nomAffiche()],
                );
                $this->sorts->retirerConditionMonstre($victime, MoteurSorts::MONSTRE_ENDORMI);

                $effets[] = [
                    'instance_id' => (int) $victime->id,
                    'nom' => $victime->nomAffiche(),
                    'degats' => $resultat->degats,
                    'pv_body_apres' => $resultatMort['pv_body'],
                    'vaincu' => $resultatMort['vaincu'],
                    'changement_phase' => $resultatMort['changement_phase'],
                    'reaction_monstre' => $resultatMort['reaction'],
                    'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
                ];

                continue;
            }

            $cleMonstre = MoteurDread::REFLET_CONDITIONS[$condition] ?? null;

            if ($cleMonstre !== null) {
                $this->sorts->poserConditionMonstre($victime, $cleMonstre);
                $effets[] = [
                    'instance_id' => (int) $victime->id,
                    'nom' => $victime->nomAffiche(),
                    'condition' => $cleMonstre,
                ];

                continue;
            }

            // *Commandement* renvoyé : la créature se retourne sur le plus
            // proche des siens, ici et maintenant.
            $proche = $touches
                ->filter(fn (InstanceMonstre $i) => (int) $i->id !== (int) $victime->id
                    && (int) $i->pv_body > 0)
                ->sortBy(fn (InstanceMonstre $i) => abs((int) $i->position_x - (int) $victime->position_x)
                    + abs((int) $i->position_y - (int) $victime->position_y))
                ->first();

            if ($proche !== null) {
                $effets[] = ['commande' => true, ...$this->frapperEntreMonstres($quete, $victime, $proche)];
            }
        }

        return ['lanceur' => $lanceur->nomAffiche(), 'effets' => $effets];
    }

    /**
     * Les monstres actifs et révélés d'une salle donnée.
     *
     * @param  list<array<string, mixed>>  $salles
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    private function monstresDeLaSalle(Quete $quete, array $salles, int $salle)
    {
        return $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->with('monstre')->get()
            ->filter(fn (InstanceMonstre $i) => $i->position_x !== null
                && Salles::indexDe($salles, (int) $i->position_x, (int) $i->position_y) === $salle)
            ->values();
    }

    private function resoudreUsageObjet(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        // L'entrée choisie devient l'option (`inventaire_id`, `cibles`, `cout`).
        $option['parametres'] = $this->entreeChoisie($option, $parametres, 'objets');

        $ligne = $personnage->inventaire()->with('objet')
            ->where('id', (int) data_get($option, 'parametres.inventaire_id', 0))->first();
        $effet = (array) ($ligne?->objet?->effet ?? []);

        if ($ligne === null) {
            throw ValidationException::withMessages(['option_id' => "Cet objet n'est pas dans votre sac."]);
        }

        $payload = [
            'type' => 'usage_objet',
            'option_id' => $option['id'] ?? null,
            'libelle' => $option['libelle'] ?? null,
            'objet' => $ligne->objet?->nom,
        ];

        // ⚠ `parametres.cibles` de l'option EST la liste blanche : c'est le
        // joueur qui envoie `cible_id`, et rien d'autre ne le contraint. Sans
        // cette vérification on viserait n'importe quelle créature de la quête,
        // hors de vue et hors de portée — la leçon du ciblage en deux temps.
        $cibleId = (int) data_get($parametres, 'cible_id', 0);
        $legales = array_column((array) data_get($option, 'parametres.cibles', []), 'id');

        // Une cible EXIGÉE mais ABSENTE n'est pas une cible illégale : « illégale »
        // ne se dit que quand une cible est fournie et hors de la liste (2026-10-17 —
        // le même « Cible requise » que les sorts, même forme).
        if ($legales !== [] && $cibleId < 1) {
            throw ValidationException::withMessages(['parametres' => 'Cible requise : parametres.cible_id parmi les cibles légales de cet objet.']);
        }

        if ($legales !== [] && ! in_array($cibleId, array_map('intval', $legales), true)) {
            throw ValidationException::withMessages(['parametres' => 'Cible illégale pour cet objet.']);
        }

        // ⚠ LE CRÉNEAU DÉPEND DE L'OBJET, pas du type d'option. La liste mêle
        // du gratuit (potion, chausse-trappes, fumigène) et du payant (l'eau
        // bénite, « instead of attacking ») : `creneauOption()` tranche sur le
        // TYPE et ne peut donc pas décider ici. L'option est `objet_libre`, et
        // c'est cette branche qui dépense l'action quand l'objet l'exige.
        if ((string) data_get($option, 'parametres.cout') === 'action') {
            $etat->update(['a_agi' => true]);
        }

        // ARTEFACTS ACTIVABLES (2026-09-03) — testés AVANT les autres branches
        // parce que `activable` est ce qui les distingue : la Poudre est un
        // consommable et retomberait sinon dans la branche des potions, où
        // `MoteurPotions` ne saurait ni la cibler ni lire son mode de
        // déplacement.
        if (! empty($effet['activable'])) {
            $payload += $this->resoudreArtefactActivable($quete, $personnage, $ligne, $effet, $cibleId);

            // ⚠ Un artefact à CHARGES ne traverse pas la queue de méthode qui
            // décrémente la pile — celle-là est écrite pour les trois
            // consommables de matériel. Sa destruction au dernier usage est
            // tenue par `MoteurCharges::consommer()` (René, 2026-09-16).
            // ⚠ `consommerUsage()` dépense CE QUI LIMITE l'objet : la fenêtre
            // « une fois par quête » si sa carte en déclare une, la charge s'il
            // porte un total fini. Les deux notions coexistent — l'Arc de
            // Vindication a bien 4 flèches, pas une cadence.
            if (isset($effet['charges']) || isset($effet['frequence'])) {
                $this->charges->consommerUsage($ligne, $etat, differerDestruction: true);

                // ⚠ Deux comptes distincts, et la charge utile les distingue :
                // `charges_restantes` n'a de sens que pour une pièce à total
                // fini (l'arc et ses flèches) ; une pièce à cadence rend
                // `usage_restant: false`, parce qu'il n'y a rien à décompter —
                // sa fenêtre est simplement fermée jusqu'à la quête suivante.
                $payload['charges_restantes'] = $this->charges->restantes($ligne->fresh());
                $payload['usage_restant'] = $this->charges->utilisable($ligne->fresh(), $etat);

                $retour = $this->journaliserUsageObjet($groupe, $payload, $acteur);
                // Destruction APRÈS la ligne d'usage, pour l'ordre du fil.
                $this->charges->detruireSiEpuise($ligne);

                return $retour;
            }
        } elseif (! empty($effet['tue_creatures'])) {
            $payload += $this->resoudreEauBenite($groupe, $quete, $etat, $cibleId, $effet);
        } elseif (! empty($effet['pose_chausse_trappes'])) {
            $payload += $this->poserChausseTrappes($quete, $personnage, $etat);
        } elseif (! empty($effet['enfume_monstre_adjacent'])) {
            $payload += $this->enfumerMonstre($groupe, $quete, $etat, $cibleId);
        } elseif (! empty($effet['invoque_squelettes_hearthkin'])) {
            $payload += $this->resoudreCorHearthkin($groupe, $quete, (int) $ligne->objet_id);
        } elseif ($ligne->objet?->categorie === 'consommable') {
            // ⚠ `MoteurPotions` reste L'AUTORITÉ — restrictions de classe,
            // `une_par_tour`, relève sur soin, décrément de la pile. On lui
            // délègue au lieu de réimplémenter : c'est aussi lui que la feuille
            // de réaction appelle quand un héros tombe.
            //
            // ⚠ CIBLE ADJACENTE (René, 2026-09-11) : `$cibleId` peut désigner
            // un AUTRE héros que le porteur (`effet.cible: heros_adjacent`,
            // « Potion de rage guerrière » tendue à un voisin). `boire()` fait
            // porter la restriction de classe sur ce buveur via son 4ᵉ
            // paramètre — jamais sur le porteur, sans quoi la carte serait
            // contournée en silence. On revalide le tombé ici comme
            // `cibleHerosArtefact()` le fait pour les artefacts : l'état a pu
            // changer entre la génération du menu (déjà validée ci-dessus
            // contre `$legales`, la liste blanche) et la soumission du choix.
            $buveur = $personnage;

            if ($cibleId > 0 && $cibleId !== $personnage->id) {
                $buveur = $quete->etatsPersonnages()
                    ->where('personnage_id', $cibleId)->where('tombe', false)
                    ->with('personnage')->first()?->personnage;

                if ($buveur === null) {
                    throw ValidationException::withMessages([
                        'parametres' => 'Ce héros ne peut plus recevoir cette potion.',
                    ]);
                }
            }

            $payload += ['potion' => app(MoteurPotions::class)->boire($personnage, $ligne, [], $buveur)];

            return $this->journaliserUsageObjet($groupe, $payload, $acteur);
        } else {
            throw ValidationException::withMessages(['option_id' => "Cet objet ne s'utilise pas ainsi."]);
        }

        // Perdu à l'usage — les trois cartes le disent chacune à sa façon
        // (« discarded after use », « the caltrops are lost », « the smoke bomb
        // is lost »).
        if ((int) $ligne->quantite > 1) {
            $ligne->decrement('quantite');
        } else {
            $ligne->delete();
        }

        $payload['perdu'] = true;

        return $this->journaliserUsageObjet($groupe, $payload, $acteur);
    }

    /**
     * Journal d'un usage d'objet — un seul endroit, parce que la branche
     * potion sort plus tôt (`MoteurPotions` gère lui-même la pile).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function journaliserUsageObjet(Groupe $groupe, array $payload, array $acteur): array
    {
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * EAU BÉNITE — « You may use the holy water instead of attacking. It kills
     * any undead creature (skeleton, zombie, or mummy). »
     *
     * La carte ne donne AUCUNE portée : on retient la ligne de vue, comme la
     * Flèche de Vindication, l'autre effet du jeu qui frappe sans jet. C'est
     * une décision de portage, consignée en doc 16 §10.
     *
     * @param  array<string, mixed>  $effet
     * @return array<string, mixed>
     */
    private function resoudreEauBenite(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        int $cibleId,
        array $effet,
    ): array {
        $instance = $quete->instancesMonstres()->with('monstre')
            ->where('id', $cibleId)
            ->where('etat', 'actif')->where('revele', true)->first();

        if ($instance === null) {
            throw ValidationException::withMessages(['option_id' => 'Cette créature n\'est plus là.']);
        }

        if (! $this->nomBaseParmi($instance, (array) $effet['tue_creatures'])) {
            throw ValidationException::withMessages([
                'option_id' => "L'eau bénite ne fait rien à {$instance->nomAffiche()}.",
            ]);
        }

        if (! $this->grille($quete)->ligneDeVueEmprise(
            (int) $etat->position_x, (int) $etat->position_y,
            (int) $instance->position_x, (int) $instance->position_y,
            $instance->monstre->emprise()['l'], $instance->monstre->emprise()['h'],
        )) {
            throw ValidationException::withMessages(['option_id' => 'Cette créature n\'est pas en vue.']);
        }

        // UNIQUE point de passage de la mort d'un monstre — même « mise à
        // mort instantanée » qu'une carte peut nommer passe par lui : aucun
        // monstre à phases du catalogue n'est mort-vivant aujourd'hui, mais
        // rien ne garantit que ça reste vrai demain, et deux implémentations
        // de la mort d'un monstre sont le défaut que ce chantier corrige.
        // `$etat->personnage` en 5e argument : FAVEUR « Peacekeeper » si
        // cette eau bénite achève réellement la cible (chemin resté muet
        // jusqu'au 2026-10-08 — il n'avait jamais été câblé du tout).
        $resultatMort = $this->degats->infligerAMonstre(
            $instance, (int) $instance->pv_body, MoteurDegats::SOURCE_EAU_BENITE, [], $etat->personnage,
        );
        $this->diffuserBark($groupe, $instance, $resultatMort['vaincu'] ? 'mort' : 'touche');

        return [
            'cible' => ['instance_id' => $instance->id, 'nom' => $instance->nomAffiche()],
            'tuee' => $resultatMort['vaincu'],
            'changement_phase' => $resultatMort['changement_phase'],
            'reaction_monstre' => $resultatMort['reaction'],
            'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
        ];
    }

    /**
     * Pose une tuile de chausse-trappes sur la case OCCUPÉE par le héros —
     * « Place a caltrops tile on any one square you move through », et la case
     * où il se tient en fait partie.
     *
     * @return array<string, mixed>
     */
    private function poserChausseTrappes(Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat): array
    {
        $carte = $quete->carte;

        if ($carte === null || $etat->position_x === null) {
            throw ValidationException::withMessages(['option_id' => 'Impossible de poser ici.']);
        }

        $x = (int) $etat->position_x;
        $y = (int) $etat->position_y;

        foreach ($this->chausseTrappes($quete) as $tuile) {
            if ((int) $tuile['x'] === $x && (int) $tuile['y'] === $y) {
                throw ValidationException::withMessages(['option_id' => 'Cette case en porte déjà.']);
            }
        }

        $grille = (array) $carte->grille;
        $grille['chausse_trappes'] = [
            ...$this->chausseTrappes($quete),
            ['x' => $x, 'y' => $y, 'pose_par' => (int) $personnage->id],
        ];
        $carte->update(['grille' => $grille]);

        return ['case' => ['x' => $x, 'y' => $y]];
    }

    /**
     * BOMBE FUMIGÈNE — « A thick cloud of colored smoke envelops any one
     * monster adjacent to you. »
     *
     * @return array<string, mixed>
     */
    private function enfumerMonstre(Groupe $groupe, Quete $quete, EtatPersonnageQuete $etat, int $cibleId): array
    {
        $instance = $quete->instancesMonstres()->with('monstre')
            ->where('id', $cibleId)
            ->where('etat', 'actif')->where('revele', true)->first();

        // « adjacent to you » : au contact de N'IMPORTE laquelle des cases de la figure, orthogonal comme partout.
        if ($instance === null || $instance->position_x === null
            || ! $instance->touche((int) $etat->position_x, (int) $etat->position_y)) {
            throw ValidationException::withMessages(['option_id' => 'Aucune créature à votre contact ici.']);
        }

        $this->sorts->poserConditionMonstre($instance, MoteurSorts::MONSTRE_ENFUME);

        return [
            'cible' => ['instance_id' => $instance->id, 'nom' => $instance->nomAffiche()],
            'enfume' => true,
        ];
    }

    /**
     * COR DES HEARTHKIN (First Light, FL-Q p. 6) : « each hero places a
     * Hearthkin Skeleton on a square within their room or corridor ». Un
     * Squelette par héros DEBOUT de la quête, chacun dans SA propre zone —
     * jamais seulement celle du souffleur, la carte parle de CHAQUE héros.
     *
     * Un allié APPELÉ, posé par `AlliesInvoques::poser()` comme le Raptor du
     * brassard : `invoque_par_objet_id` = le cor, donc `AlliesInvoques::purger()`
     * le retire en fin de quête, victoire ou échec, AVANT l'entretien. Sans ce
     * marqueur il survivait à la quête et payait 10 po (2026-10-09 : le commentaire
     * d'alors affirmait une purge qui ne visait pas ces lignes). `recruteur_personnage_id`
     * = le héros qui contrôle ce squelette-ci. Les DEUX divergences avec le
     * texte de la carte sont nommées sur `App\Engine\MotsClesEquipement::INVOQUE_SQUELETTES_HEARTHKIN`.
     *
     * ⚠ Un héros TOMBÉ ne pose rien (NOTRE arbitrage) : un héros à terre ne
     * joue aucun tour, un allié qu'il « contrôlerait » sans jamais pouvoir le
     * faire jouer n'aurait aucun sens. ⚠ Un héros sans zone libre (salle ou
     * couloir saturé) n'en reçoit tout simplement pas — mieux qu'un échec dur
     * sur un geste dont le texte ne prévoit aucune condition.
     *
     * @return array<string, mixed>
     */
    private function resoudreCorHearthkin(Groupe $groupe, Quete $quete, int $objetId): array
    {
        $squelette = Mercenaire::where('nom', 'Squelette Hearthkin')->first();
        $carte = $quete->carte;

        if ($squelette === null || $carte === null) {
            return ['squelettes_invoques' => []];
        }

        $grille = $this->grille($quete);
        $prises = [];
        $invoques = [];

        foreach ($quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->with('personnage')->get() as $etatHeros) {
            $heros = $etatHeros->personnage;

            if ($heros === null) {
                continue;
            }

            $case = $this->caseLibrePourSquelette(
                $carte, $grille, (int) $etatHeros->position_x, (int) $etatHeros->position_y, $prises,
            );

            if ($case === null) {
                continue; // zone saturée : ce héros n'a nulle part où poser le sien
            }

            $allie = app(AlliesInvoques::class)->poser($groupe, $squelette, $heros, $objetId, $case['x'], $case['y']);

            $invoques[] = [
                'personnage_id' => $heros->id,
                'personnage' => $heros->nom,
                'allie_id' => $allie->id,
                'x' => $case['x'],
                'y' => $case['y'],
            ];
        }

        return ['squelettes_invoques' => $invoques];
    }

    /**
     * Une case LIBRE de la zone (salle ou couloir, `ZoneFouille` — même
     * notion que « Fouiller la zone », déjà « the room or corridor you are
     * in ») qui contient `($hx, $hy)`. `$prises` est tenue PAR L'APPELANT à
     * travers tous les héros du même appel : la `Grille` prise au début de
     * `resoudreCorHearthkin()` ne voit aucun des squelettes posés dans la
     * même boucle, donc rien d'autre n'empêcherait deux héros de la même
     * salle de se voir attribuer la même case.
     *
     * @param  array<string, true>  &$prises  clés « x,y » déjà attribuées
     * @return array{x: int, y: int}|null
     */
    private function caseLibrePourSquelette(Carte $carte, Grille $grille, int $hx, int $hy, array &$prises): ?array
    {
        $zone = ZoneFouille::de((array) $carte->grille, $hx, $hy);
        $largeur = (int) ($carte->grille['largeur'] ?? 0);
        $hauteur = (int) ($carte->grille['hauteur'] ?? 0);

        for ($y = 0; $y < $hauteur; $y++) {
            for ($x = 0; $x < $largeur; $x++) {
                $cle = "{$x},{$y}";

                if (isset($prises[$cle]) || ! $zone->contient($x, $y) || ! $grille->estTraversable($x, $y)) {
                    continue;
                }

                $prises[$cle] = true;

                return ['x' => $x, 'y' => $y];
            }
        }

        return null;
    }

    private function resoudreActionnerLevier(
        Groupe $groupe,
        Quete $quete,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $lx = (int) data_get($option, 'parametres.levier.x', -1);
        $ly = (int) data_get($option, 'parametres.levier.y', -1);

        $leviers = $quete->carte === null ? []
            : $this->portes->leviersAdjacents($quete->carte, (int) $etat->position_x, (int) $etat->position_y);

        $levier = collect($leviers)->first(fn ($l) => $l['x'] === $lx && $l['y'] === $ly);

        if ($levier === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucun levier adjacent à cette position.']);
        }

        // Un levier DÉJÀ FORCÉ (sa porte est ouverte) n'est plus une action : le
        // menu ne la propose pas (`MenuMoteur`), et le résolveur la refuse au même
        // prédicat — sinon un geste sans effet serait accepté, avec `force: true`
        // et aucune porte à nommer.
        if (! $levier['actionnable']) {
            throw ValidationException::withMessages(['option_id' => 'Ce levier a déjà été actionné : la porte qu\'il commande est ouverte.']);
        }

        // JET DE BODY depuis le 2026-08-24 (décision de René) : un levier ne
        // s'abaisse plus d'une pichenette. C'est le principal emploi de
        // `attribut_body` — un levier est toujours là, quand un piège détecté au
        // contact et une fosse sur le trajet sont des accidents.
        //
        // ⚠ RETENTABLE sans limite, contrairement aux épreuves : c'est ce qui
        // autorise une salle à ne tenir qu'à ce levier sans jamais se sceller.
        // Le prix est le créneau d'ACTION, dépensé tour après tour — et c'est
        // aussi pour ça que l'option a quitté les interactions gratuites.
        //
        // ⚠ La difficulté est PLAFONNÉE au meilleur Body du groupe : un levier
        // que la compagnie ne peut pas gagner n'est pas un obstacle, c'est une
        // impasse déguisée en choix.
        // Le héros vient de son ÉTAT : `resoudreActionnerLevier()` ne l'a jamais
        // reçu en paramètre, l'action étant gratuite et anonyme jusqu'ici.
        $forceur = $etat->personnage;
        $body = $this->desDeBody($forceur);
        $desBody = $body['des'];

        $difficulte = DifficulteBody::plafonnee($quete, (int) ($levier['difficulte'] ?? 2));
        $resultat = (new JetCompetence($this->des))->resoudre($desBody, $difficulte);

        $jet = [
            'attribut' => 'body',
            'difficulte' => $difficulte,
            'des_lances' => $desBody,
            ...($body['modificateurs'] !== [] ? ['modificateurs' => $body['modificateurs']] : []),
            'succes' => $resultat->succes,
            'issue' => $resultat->issue->value,
            'faces' => array_map(fn ($face) => $face->value, $resultat->faces),
        ];

        if (! $resultat->estReussi()) {
            $payload = [
                'type' => 'actionner_levier',
                'option_id' => $option['id'],
                'libelle' => $option['libelle'] ?? null,
                'levier' => ['x' => $lx, 'y' => $ly, 'levier_id' => $levier['levier_id']],
                'jet' => $jet,
                'force' => false,
                'portes_ouvertes' => [],
            ];

            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // Les portes que CE geste ouvre : celles du levier, ET les jumelles de leur
        // seuil que `MoteurPortes::ouvrir()` entraîne avec elles (un seuil large
        // s'ouvre d'un coup). Le payload les NOMME toutes, décidées par la
        // comparaison à l'état d'avant : une liste lue seulement pendant la boucle
        // oubliait la jumelle, et une réussite sans porte nommée se lisait comme un
        // levier sans effet (Morcar, 2026-10-09).
        $fermeesAvant = [];
        foreach ($this->portes->portes($quete->carte) as $index => $porte) {
            if (($porte['etat'] ?? null) !== MoteurPortes::ETAT_OUVERTE) {
                $fermeesAvant[$index] = $porte;
            }
        }

        foreach ($fermeesAvant as $index => $porte) {
            if (($porte['verrou']['type'] ?? null) === 'levier'
                && (string) ($porte['verrou']['levier_id'] ?? '') === (string) $levier['levier_id']) {
                $this->portes->ouvrir($groupe, $quete->carte, $index, 'levier', $acteur);
            }
        }

        $portesOuvertes = [];
        foreach ($fermeesAvant as $index => $porte) {
            if (($this->portes->portes($quete->carte)[$index]['etat'] ?? null) === MoteurPortes::ETAT_OUVERTE) {
                $portesOuvertes[] = $porte;
            }
        }

        $ouvertes = array_map(
            static fn (array $porte) => ['x' => (int) $porte['x'], 'y' => (int) $porte['y']],
            $portesOuvertes,
        );

        // Un levier ouvre une porte : la salle derrière se révèle, comme si un
        // héros l'avait poussée lui-même.
        $this->revelerDerriere($groupe, $quete, $portesOuvertes);

        $payload = [
            'type' => 'actionner_levier',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'levier' => ['x' => $lx, 'y' => $ly, 'levier_id' => $levier['levier_id']],
            'jet' => $jet,
            'force' => true,
            'portes_ouvertes' => $ouvertes,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * « Fouiller — trésor » (doc 14 §3.2) : on PIOCHE une carte de fouille, à la
     * HeroQuest. Le deck est bâti au démarrage de la quête (DeckFouille) et
     * pioché SANS REMISE — la composition du gabarit est donc garantie, là où
     * l'ancien tirage pondéré n'en donnait qu'une espérance biaisée.
     *
     * Issues : `tresor` (or au groupe) · `potion` (rangée au sac du fouilleur) ·
     * `artefact` (le coffre désigné, une arme unique, au plus une par quête) ·
     * `errant` (monstre instancié au contact, sans plafond — sa carte revient
     * sous le paquet ; il jouera au tour des monstres) · `piege` (« Piège de coffre » appliqué TOUT
     * DE SUITE au fouilleur, jamais posé sur la grille) · `rien`.
     *
     * La **salle-coffre ne consomme aucune carte** : son butin est un bonus net.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /**
     * Fouiller un MEUBLE au contact (doc 17) — coffre, tombeau, armoire…
     *
     * Une fois par HÉROS (2026-08-17), dans la table propre au meuble, à contenu
     * FINI (2026-11-07) : un sac de jetons — le jeton tiré sort du sac, « rien »
     * y est remis —, et le coffre (`un_seul_butin`) ne rend qu'un butin pour tout
     * le groupe — `MoteurMobilier`.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /** La table 2d6 du trésor du tournoi (F9528 p. 13) : seuil haut → issue. */
    public const TRESOR_TOURNOI = [
        2 => ['issue' => 'piege', 'piege' => 'Piège explosif', 'degats' => 3],
        4 => ['issue' => 'piege', 'piege' => 'Gaz empoisonné', 'degats' => 2],
        6 => ['issue' => 'piege', 'piege' => 'Piège à flèche', 'degats' => 1],
        7 => ['issue' => 'objet', 'objet' => 'Hache de bataille en os'],
        9 => ['issue' => 'or', 'or' => 100],
        11 => ['issue' => 'or', 'or' => 200],
        12 => ['issue' => 'or', 'or' => 300],
    ];

    /**
     * MODE ARÈNE, lot T5 — la fouille d'un COFFRE DU TOURNOI : « roll two red dice to determine the result, then remove
     * the treasure chest from the board » (F9528 p. 13). Pièges : dégâts au fouilleur (point de passage
     * `MoteurDegats::infligerAHeros()`, source piège). Hache de bataille en os : dans le sac de la DOUBLURE — elle « sert
     * jusqu'à la fin du combat » et disparaît avec elle. Or : à la bourse du combat, qui ne sort jamais de l'arène.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function tresorDuTournoi(Groupe $groupe, Quete $quete, Personnage $personnage, int $index, array $option, array $acteur): array
    {
        $des = [$this->des->d6(), $this->des->d6()];
        $total = array_sum($des);
        $ligne = collect(self::TRESOR_TOURNOI)->first(fn ($l, $seuil) => $total <= $seuil);

        // Le coffre quitte le plateau.
        $carte = $quete->carte;
        $grille = $carte->grille;
        $mobilier = (array) ($grille['mobilier'] ?? []);
        unset($mobilier[$index]);
        $grille['mobilier'] = array_values($mobilier);
        $carte->update(['grille' => $grille]);
        $quete->unsetRelation('carte');

        $payload = [
            'type' => 'tresor_tournoi', 'option_id' => $option['id'], 'nom' => $personnage->nom,
            'des' => $des, 'total' => $total, 'issue' => $ligne['issue'],
        ];

        if ($ligne['issue'] === 'piege') {
            $subis = $this->degats->infligerAHeros($personnage, (int) $ligne['degats'], MoteurDegats::SOURCE_PIEGE, ['piege' => $ligne['piege']]);
            $payload += ['piege' => $ligne['piege'], 'degats' => (int) $subis];
        } elseif ($ligne['issue'] === 'objet') {
            $payload['objet'] = $this->remettreButin(['objet_id' => (int) Objet::where('nom', $ligne['objet'])->value('id')], $personnage, 'objet');
            $payload['nom_objet'] = $ligne['objet'];
        } else {
            app(Bourses::class)->verser($groupe, (int) $ligne['or'], $personnage);
            $payload['or'] = (int) $ligne['or'];
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    private function resoudreFouilleMobilier(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $index = (int) data_get($option, 'parametres.index', -1);
        $carteQuete = $quete->carte;

        if ($carteQuete === null) {
            throw ValidationException::withMessages(['option_id' => 'Cette quête n\'a pas de carte.']);
        }

        // Mode classique : pas de fouille de meuble (le menu ne l'offre pas, le résolveur la refuse — `MenuMoteur`).
        if ($quete->estConstruite()) {
            throw ValidationException::withMessages(['option_id' => 'En mode classique, on fouille le trésor de la salle, pas un meuble.']);
        }

        // Revalidé ici : le menu peut dater d'avant qu'un compagnon ne vide le
        // meuble, ou d'avant un déplacement qui a éloigné le héros.
        $adjacents = $this->mobilier->fouillablesAdjacents(
            $carteQuete, (int) $etat->position_x, (int) $etat->position_y, (int) $personnage->id,
        );
        $meuble = collect($adjacents)->firstWhere('index', $index);

        if ($meuble === null) {
            throw ValidationException::withMessages([
                'option_id' => 'Ce meuble n\'est plus à ta portée, ou tu l\'as déjà fouillé.',
            ]);
        }

        // COFFRE DU TOURNOI (lot T5, F9528 p. 13) : sa propre table, et il quitte le plateau.
        if (! empty($meuble['entree']['tresor_tournoi'])) {
            return $this->tresorDuTournoi($groupe, $quete, $personnage, $index, $option, $acteur);
        }

        // « Premier » lu AVANT de marquer : personne n'a encore fouillé ce meuble.
        $premierAuMeuble = (array) ($meuble['entree']['fouille_par'] ?? []) === [];
        $salleMeuble = (int) ($meuble['entree']['salle'] ?? -1);

        $this->mobilier->marquerFouille($carteQuete, $index, (int) $personnage->id);

        $entete = [
            'type' => 'fouille_mobilier',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'mobilier' => $meuble['nom'],
        ];

        // CAISSE DE RAVITAILLEMENT (Against the Ogre Horde p. 5) : « The first
        // hero to search for treasure in a room containing one of these chests
        // will find 4 Potions of Healing. » AU CONTACT depuis le 2026-10-02
        // (René) — le premier qui l'ouvre prend les 4 potions, les suivants la
        // trouvent vide. Butin FIXE : pas de table, pas de tirage.
        if ($meuble['nom'] === 'Caisse de ravitaillement') {
            if (! $premierAuMeuble) {
                $payload = $this->appliquerButin(['issue' => 'rien'], $entete + ['caisse_vide' => true], $groupe, $quete, $personnage, $etat, duDeck: false);
            } else {
                $potion = Objet::where('nom', 'Potion de guérison')->first();
                $objets = [];

                for ($i = 0; $i < 4; $i++) {
                    $objets[] = $this->remettreButin(['objet_id' => $potion?->id ?? 0], $personnage, 'objet');
                }

                $payload = [...$entete, 'issue' => 'caisse_ravitaillement', 'caisse_ravitaillement' => true, 'objets' => $objets];
            }

            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // COFFRE DÉSIGNÉ (salle du fond, passages secrets — `DeckFouille`) :
        // c'est en fouillant un COFFRE de cette salle, au contact, qu'on prend
        // sa récompense (René, 2026-10-02), une seule fois pour le groupe
        // (`coffres_ouverts`). Elle REMPLACE la table ordinaire du coffre : le
        // coffre de la quête EST ce coffre-là.
        if ($meuble['nom'] === 'Coffre' && $salleMeuble >= 0 && $quete->coffrePlein($salleMeuble)) {
            $quete->marquerCoffreOuvert($salleMeuble);
            $payload = $this->appliquerButin(
                $this->deck->carteCoffre($quete, $salleMeuble), $entete + ['coffre_quete' => true],
                $groupe, $quete, $personnage, $etat,
            );

            // LE COFFRE ne rend qu'un résultat (René, 2026-11-07) : sa récompense prise, il est vide pour le groupe —
            // avant, les fouilleurs suivants retombaient sur sa table ordinaire.
            if (MoteurMobilier::unSeulButin($meuble['type'])) {
                $this->mobilier->noterTirage($carteQuete->refresh(), $index, null, true);
                $payload['meuble_vide'] = true;
            }

            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // TABLE PROPRE AU MEUBLE (`mobiliers.effet.fouille`), depuis le
        // 2026-08-17 — et non plus une carte du deck de la quête.
        //
        // Le deck rendait un râtelier d'armes capable de donner une potion de
        // soin, et consommait au passage une carte que la fouille des salles
        // aurait tirée. Chaque meuble a maintenant son butin plausible, et le
        // deck reste au service des salles.
        // Niveau MOYEN du groupe : c'est lui qui incline les chances de rareté
        // (`RareteButin`), via `niveauMoyenDuButin()` — le même calcul que la
        // destruction de mobilier et que l'épreuve du Grimoire.
        $herosEngages = $this->herosEngages($quete);
        $niveauMoyen = $this->niveauMoyenDuButin($herosEngages);

        // `rarete_butin_amelioree` (Œil du prix, explorateur) : le FOUILLEUR
        // décale la table d'un cran. Exprimé en niveaux plutôt qu'en poids —
        // `RareteButin` n'a qu'une seule courbe et il vaut mieux avancer dessus
        // que lui en inventer une seconde, qui divergerait au prochain
        // rééquilibrage. ⚠ La courbe SATURE à la dernière tranche (doc 01 §5 :
        // pas de plafond de niveau), donc le talent finit par ne plus rien
        // ajouter à très haut niveau — c'est cohérent, pas un oubli.
        $niveauMoyen += $this->talents->valeur($personnage, 'rarete_butin_amelioree');
        $this->annoncerOeilDuPrix($personnage);

        // Maîtrises du groupe PRÉSENT : un meuble ne rend pas une potion que
        // personne ici ne pourra boire (décision de René, 2026-08-17).
        $tagsAccessibles = $this->equipement->tagsAccessiblesAux($herosEngages);

        // SIXIÈME SENS (Explorateur) — « quand tu tires une carte de piège,
        // remets-la sous le paquet et tire-en une autre ».
        //
        // ⚠ Il vaut ICI AUSSI. Le tombeau et l'établi peuvent mordre depuis le
        // 2026-08-17 ; ne pas rebrancher la capacité sur ce chemin l'aurait
        // rabotée en silence, alors que sa formulation ne parle pas du deck mais
        // du geste — on repioche. Sur une table pondérée, « repiocher » c'est la
        // relancer, et c'est le port le plus fidèle qu'elle permette.
        //
        // ⚠ UN SEUL POINT DE PASSAGE : `piocherAvecSixiemeSens()`, le même que la
        // fouille de salle — il ne reçoit que le GESTE de tirer. Ce chemin en a
        // porté sa propre copie (condition, dépense, annonce) ; deux copies d'une
        // règle trop simple pour qu'on en voie une dériver, c'est le défaut le
        // plus répété du projet. Niveau et maîtrises ne changent pas entre les
        // deux tirages : la relance rejoue donc la même table, sans recalculer
        // (ni ré-annoncer l'Œil du prix).
        // FLAIR DU PISTEUR (lot B) : un résultat négatif de la table se refait ici aussi, au même point de tirage.
        // Boîtes du thème du groupe (2026-10-29) : une pièce boîtée hors thème ne sort jamais de cette table.
        // CONTENU FINI (2026-11-07) : les résultats déjà sortis de CE meuble n'y sont plus (`MoteurMobilier::tireesDe()`).
        $boites = BestiaireGroupe::duGroupe($groupe)->boites;
        [$carte, $ecartee] = $this->piocherAvecFlair(
            $personnage, $etat,
            fn (): array => $this->mobilier->tirerButin($meuble['type'], $niveauMoyen, $tagsAccessibles, $boites, MoteurMobilier::tireesDe($meuble['entree'])),
        );

        // L'index de l'entrée tirée sert au décompte, jamais au payload. La carte écartée par une relance retourne
        // dans la table : elle n'est pas comptée.
        $entreeTable = isset($carte['table_index']) ? (int) $carte['table_index'] : null;
        unset($carte['table_index']);

        if ($ecartee !== null) {
            $entete['carte_ecartee'] = $ecartee; // l'issue écartée (`'piege'`…), jamais la carte entière
        }

        $payload = $this->appliquerButin($carte, $entete, $groupe, $quete, $personnage, $etat, duDeck: false);

        // CONTENU FINI (René, 2026-11-07) : ce qui vient de sortir n'est plus dans ce meuble — « rien » excepté, et un
        // butin que personne ici ne pouvait prendre (`objet_indisponible`, publié en `rien`) y reste. Dont il ne reste
        // que « rien », le meuble est VIDE pour le groupe et quitte le menu. LE COFFRE (`un_seul_butin`) : son premier
        // butin le vide ; un piège ne le vide pas et rend sa fouille au héros — il gardait le trésor, il ne l'a pas pris.
        $donne = ($payload['issue'] ?? 'rien') !== 'rien';
        $tirees = MoteurMobilier::tireesDe((array) (($carteQuete->refresh()->grille['mobilier'] ?? [])[$index] ?? []));

        if ($donne && $entreeTable !== null) {
            $tirees[$entreeTable] = ($tirees[$entreeTable] ?? 0) + 1;
        }

        $unSeulButin = MoteurMobilier::unSeulButin($meuble['type']);
        $vider = ($unSeulButin && $donne && $payload['issue'] !== 'piege')
            || ! $this->mobilier->resteUnButin($meuble['type'], $tirees, $boites);

        $this->mobilier->noterTirage($carteQuete, $index, $donne ? $entreeTable : null, $vider);

        if ($unSeulButin && ($payload['issue'] ?? null) === 'piege') {
            $this->mobilier->rendreFouille($carteQuete, $index, (int) $personnage->id);
        }

        if ($vider) {
            $payload['meuble_vide'] = true;
        }

        // CLÉ DE LAITON (Mage of the Mirror, F7539 quête 7 note C : « The first hero to search for treasure in this room finds a
        // tool kit in the weapons rack. […] This hero also finds a brass key. ») : le PREMIER qui fouille le râtelier qui la porte
        // reçoit la clé EN PLUS de sa table, sans tirage. `$premierAuMeuble` est lu avant `marquerFouille()` : le râtelier ne la
        // rend plus jamais. Même patron que la caisse de ravitaillement, plus haut. Sous sa propre clé — `appliquerButin()` a déjà
        // rempli `objet` avec le butin de la table.
        $objetFixe = (string) ($meuble['entree']['objet_fixe'] ?? '');
        $objetFixeId = $objetFixe !== '' && $premierAuMeuble ? (int) (Objet::where('nom', $objetFixe)->value('id') ?? 0) : 0;

        if ($objetFixeId > 0) {
            $payload['cle_de_laiton'] = $this->remettreButin(['objet_id' => $objetFixeId], $personnage, 'objet');
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    private function resoudreFouilleTresor(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $salle = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);

        if ($salle === null) {
            throw ValidationException::withMessages(['option_id' => 'On ne fouille un trésor que dans une salle.']);
        }

        // Lot K5e : salle qu'on ne fouille pas (`regles.sans_fouille`) — trésor et trésor caché passent ici tous deux.
        if ($quete->fouilleInterditeEn((int) $etat->position_x, (int) $etat->position_y)) {
            throw ValidationException::withMessages(['option_id' => 'Cette salle ne se fouille pas.']);
        }

        // PLANQUE (mode classique, lot E2) : une fouille du trésor par quête, tous héros confondus — comme au menu.
        if (app(\App\Partie\Classique\Planque::class)->fouilleFermee($quete, (int) $salle)) {
            throw ValidationException::withMessages(['option_id' => 'La planque a déjà été fouillée cette quête.']);
        }

        // Une seule fouille de trésor par salle (anti-farm) : on marque la
        // salle EN BASE (§2.16 — comme l'exploration, c'est de l'état durable).
        if ($quete->aFouille($salle, (int) $personnage->id)) {
            throw ValidationException::withMessages(['option_id' => 'Tu as déjà fouillé cette salle.']);
        }

        // TRÉSOR CACHÉ (lot B, 2026-10-23) : une variante de cette fouille — même créneau, même entrée — qui
        // tire deux cartes. Le pouvoir se refuse ici comme au menu : une fois par quête, et seulement au nœud.
        $cache = ($option['type'] ?? null) === 'fouille_tresor_cache';

        if ($cache && ! $this->talents->disponible($personnage, $etat, 'fouille_meilleure_carte')) {
            throw ValidationException::withMessages(['option_id' => 'Trésor caché indisponible : une fois par quête, au nœud explorateur.']);
        }

        // SLY STORAGE (FL-Q p. 7, First Light) : « le PREMIER héros à tirer
        // une carte trésor dans une salle AVEC UNE ARMOIRE en tire DEUX,
        // résolues dans l'ordre. » « Premier » se lit sur l'état durable
        // EXISTANT (§2.16 — jamais une colonne neuve pour ça) : aucune
        // fouille de trésor n'est encore enregistrée pour cette salle, par
        // QUI QUE CE SOIT — `tresorsFouilles()` le dit déjà, et il faut
        // l'interroger AVANT que la ligne du dessous n'y inscrive la nôtre.
        $premierDeLaSalle = ! in_array($salle, $quete->tresorsFouilles(), true);
        $carteQuete = $quete->carte;
        $armoire = $premierDeLaSalle && $carteQuete !== null
            && $this->mobilier->salleContientType($carteQuete, $salle, 'Armoire');

        // COFFRE et CAISSE se fouillent AU CONTACT depuis le 2026-10-02 (René :
        // « seulement quand on est adjacent et non quand on cherche la salle »)
        // — `resoudreFouilleMobilier()`. La fouille de SALLE ne paie donc plus
        // le coffre désigné… SAUF si la salle n'a aucun coffre physique à
        // fouiller : la pose du mobilier peut refuser une pièce (plancher de
        // cases jouables), et une salle du fond sans coffre rendrait
        // l'objectif « atteindre et récupérer » impossible à remplir.
        $coffre = $quete->coffrePlein($salle)
            && ($carteQuete === null || ! $this->mobilier->salleContientType($carteQuete, $salle, 'Coffre'));
        $quete->marquerTresorFouille($salle, (int) $personnage->id);

        // EMBUSCADES (mode classique, lot E2 — G1504 p. 4) : « If a hero searches for treasure in a room with a hidden Ambush
        // monster, remove the furniture, then place the corresponding monster next to the treasure-searcher and immediately roll
        // Attack dice. The hero may then continue with their turn. » La fouille se poursuit ensuite.
        app(\App\Partie\Classique\EmbuscadesClassiques::class)->parTresor($groupe, $quete, $personnage, $etat, (int) $salle);

        // ÉVEIL PAR FOUILLE (Kellar's Keep q. 1 n.C : « If a hero searches for treasure […] the gargoyle springs to life »).
        // Annoncé au fil ; la figure joue au tour suivant du MJ (écart de calendrier écrit dans `MoteurDormants`).
        foreach ($this->dormants->fouilleDeSalle($quete, $salle) as $fil) {
            app(TamponAnnonces::class)->annoncer($groupe, $fil, ['type' => 'personnage', 'id' => $personnage->id, 'nom' => $personnage->nom]);
        }

        // Un coffre ne consomme aucune carte du deck : son butin est un bonus
        // net. La salle du fond rend l'arme unique, celles ouvertes par une porte
        // secrète rendent or ou potion. Mais UNE SEULE FOIS pour le groupe : les
        // fouilleurs suivants cherchent dans la salle et piochent normalement.
        $entete = [
            'type' => 'fouille_tresor',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'salle' => $salle,
        ];

        // NOTE DE QUÊTE (mode classique, D1) : la salle dont une note attend CETTE fouille rend ce que la note dit, et
        // aucune carte n'est tirée (LR p. 14 : la carte se pioche « sans trésor spécial prévu par le livret »). UN seul
        // point décide lequel des deux s'applique : ici. `NotesDeQuete` annonce chaque effet ; le résultat de la
        // fouille dit seulement que c'est une note qui a répondu.
        $cibleNote = ['salle' => $salle];

        // GLYPHES (mode classique, lot K6) : un glyphe encore actif de cette salle est « disturbed by looting » — le
        // parchemin ne peut plus rien pour lui. La conséquence est la note de l'auteur, juste dessous.
        app(\App\Partie\Classique\Glyphes::class)->piller($quete, (int) $salle);

        // ÉQUIPEMENT CONFISQUÉ (lot K5j) : « Each hero may search this room to retrieve all their confiscated equipment
        // and valuables » (F6646 p. 11). Le héros qui a encore des affaires à la consigne les reprend ici, et rien
        // d'autre n'est tiré — comme une note. Mode classique seulement (`Confiscation::salle()` : quête construite).
        $confiscation = app(\App\Partie\Classique\Confiscation::class);
        $salleConsigne = $confiscation->salle($quete);

        // COFFRE PIÉGÉ de l'auteur (mode classique, lot E1) : fouiller le trésor avant de l'avoir désamorcé le déclenche —
        // le fouilleur (ou toute la salle) le subit et son tour s'arrête ; la fouille rend ensuite ce que la salle contient.
        $coffrePiege = app(\App\Partie\Classique\CoffresPieges::class)->declencher($groupe, $quete, $personnage, $etat, (int) $salle);

        if ($salleConsigne !== null && $confiscation->enAttente($quete, (int) $personnage->id)
            && \App\Partie\Salles::designe((array) data_get($quete->carte?->grille, "salles.{$salle}", []), (string) $salleConsigne)) {
            $payload = $entete + ['issue' => 'consigne', 'consigne' => $confiscation->rendre($quete, $personnage)];
        } elseif (app(NotesDeQuete::class)->attend($quete, MotsClesQuete::FOUILLE_TRESOR, $cibleNote, $personnage)
            // COFFRES RENFORCÉS (mode classique, lot E2 — Morcar p. 4) : loin du coffre, la carte du paquet ; la note attend.
            && ! app(\App\Partie\Classique\CoffresRenforces::class)->noteRetenue($quete, $etat, (int) $salle)) {
            $notes = app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::FOUILLE_TRESOR, $cibleNote, $personnage);
            $payload = $entete + ['issue' => 'note', 'notes' => array_column($notes, 'repere')];
        } elseif (($richesses = app(\App\Partie\Classique\RichessesElfiques::class)->montant($quete, (int) $salle, $premierDeLaSalle)) !== null) {
            // RICHESSES ELFIQUES (mode classique, lot E2 — F7539 p. 5) : la salle à coffre que le livret ne nomme pas paie
            // sa première fouille, à la place de la carte.
            app(Bourses::class)->verser($groupe, $richesses, $personnage);
            $payload = $entete + ['issue' => 'richesses', 'or' => $richesses];
        } elseif ($coffre) {
            $quete->marquerCoffreOuvert($salle);
            $carte = $this->deck->carteCoffre($quete, $salle);
            $payload = $this->appliquerButin($carte, $entete, $groupe, $quete, $personnage, $etat);

            // TRÉSOR CACHÉ dans une salle qui livre son coffre désigné : le coffre REMPLACE le tirage. Le pouvoir
            // n'est alors ni dépensé ni appliqué, et le fil le dit — jamais une carte tirée à sa place en silence.
            if ($cache) {
                $payload['tresor_cache_sans_effet'] = true;
            }
        } else {
            $tirer = fn (): array => $this->deck->piocher($quete);

            if ($cache) {
                [$carte, $ecartee] = $this->tirerTresorCache($personnage, $etat, $quete, $tirer);
                $entete['tresor_cache'] = true;
            } else {
                // FLAIR DU PISTEUR (lot B) : une fouille négative se refait, à l'endroit même où la carte est tirée.
                [$carte, $ecartee] = $this->piocherAvecFlair($personnage, $etat, $tirer);
            }

            if ($ecartee !== null) {
                $entete['carte_ecartee'] = $ecartee;
            }

            // PLANQUE (mode classique, lot E2) : « Any Wandering Monster or Hazard cards drawn when searching the hideout do
            // not take effect and are immediately returned to the bottom of the deck. »
            $payload = app(\App\Partie\Classique\Planque::class)->carteSansEffet($quete, (int) $salle, $carte)
                ? $entete + ['issue' => 'planque', 'carte_ignoree' => (string) $carte['issue']]
                : $this->appliquerButin($carte, $entete, $groupe, $quete, $personnage, $etat);
        }

        if ($armoire) {
            // DEUXIÈME CARTE, résolue dans l'ordre. ⚠ Elle ne consomme PAS une
            // seconde entrée de `tresors_fouilles` : ce n'est pas une seconde
            // fouille du héros (Fouineur/`fouille_supplementaire` compterait
            // alors le bonus de l'armoire comme l'une de ses fouilles
            // supplémentaires), c'est le MEUBLE qui rend une carte de plus
            // pour le même geste — déjà marqué ci-dessus.
            //
            // ⚠ Le coffre de la quête, s'il y en avait un ici, est déjà
            // épuisé : `coffrePlein()` a été lu avant que `marquerTresorFouille()`
            // n'inscrive la salle, donc un second appel le trouverait faux de
            // toute façon — la seconde carte de l'armoire vient donc TOUJOURS
            // du deck ordinaire, jamais une seconde fois du coffre désigné (un
            // passage secret ou la salle du boss ne doivent pas payer double
            // parce qu'ils tombent aussi sur une armoire).
            //
            // ⚠ « Résolues dans l'ordre » ne connaît pas d'exception dans le
            // texte : si la PREMIÈRE carte est un piège — qui ferme déjà le
            // tour du héros, `a_joue` posé dans `declencherEphemere()` — ou un
            // monstre errant, la seconde se tire quand même. Rien ne la
            // conditionne à l'issue de la première : c'est l'armoire qui rend
            // deux cartes, pas le héros qui agit deux fois.
            [$carteArmoire, $ecarteeArmoire] = $this->piocherAvecSixiemeSens($personnage, $etat, fn (): array => $this->deck->piocher($quete));

            // ⚠ PAS `'armoire' => true` ici : ce drapeau dit « cette carte a
            // DÉCLENCHÉ le bonus » (lu par `SceneDeTable::fouille()` pour le
            // sous-titre de la PREMIÈRE scène) — la seconde carte, elle, EST
            // le bonus, son identité ressort déjà de `carte_armoire`.
            $enteteArmoire = [
                'type' => 'fouille_tresor',
                'option_id' => $option['id'],
                'libelle' => $option['libelle'] ?? null,
                'salle' => $salle,
            ];

            if ($ecarteeArmoire !== null) {
                $enteteArmoire['carte_ecartee'] = $ecarteeArmoire;
            }

            // Un effet automatique que rien n'annonce est injouable : le
            // payload porte `armoire` sur la carte PRINCIPALE (le pourquoi) et
            // `carte_armoire` (la seconde carte, résolue au grand complet) —
            // `JournalCombat`/`SceneDeTable` les lisent pour l'annoncer sur la
            // manette ET la table.
            $payload['armoire'] = true;
            $payload['carte_armoire'] = $this->appliquerButin(
                $carteArmoire, $enteteArmoire, $groupe, $quete, $personnage, $etat,
            );
        }

        // Le coffre piégé déclenché (lot E1) : publié comme un piège croisé (`JournalCombat::CLES_PIEGE`, liste), lu par le
        // fil et par la table au même point de passage (`piegesCroises()`).
        if ($coffrePiege !== null) {
            $payload['pieges_declenches'] = [...(array) ($payload['pieges_declenches'] ?? []), $coffrePiege];
        }

        // TABLE DU SORCIER (mode classique, lot E4 — Dread Moon p. 3) : un soin EN PLUS de la fouille, jamais à sa place (une note
        // de fouille la remplacerait). Annoncé au fil par la note `table_du_sorcier` (`TableDuSorcier::fouille()`).
        app(\App\Partie\Classique\TableDuSorcier::class)->fouille($quete, $personnage, (int) $salle);

        // REPAIRE DES VOLEURS (mode classique, lot E4 — Frozen Horror q. 10 K) : le butin volé entreposé là revient au
        // fouilleur, EN PLUS de la fouille. Annoncé comme une note (`RepaireDesVoleurs::fouille()`).
        app(\App\Partie\Classique\RepaireDesVoleurs::class)->fouille($quete, $personnage, (int) $salle);

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * MARE (Pool of Water, Jungles of Delthrak p. 4) : « If a hero searches for
     * treasure in an area containing a pool of water, they may choose to restore
     * 1 lost Body Point instead of drawing from the treasure deck. »
     *
     * C'EST une fouille de trésor — elle dépense la fouille de CE héros dans CETTE
     * salle (`marquerTresorFouille()`, comme `resoudreFouilleTresor()`) —, dont le
     * gain n'est pas une carte du deck mais le soin. ⚠ Elle ne touche donc ni au
     * deck (aucune carte tirée, aucun piège ni errant possible : c'est tout
     * l'intérêt du choix) ni au coffre désigné de la salle, que les compagnons
     * ouvriront en fouillant normalement.
     *
     * ⚠ Re-validée comme les autres choix du menu : une salle, une mare dans cette
     * salle, une fouille non encore dépensée, un point réellement perdu.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreBoireALaMare(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $salle = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);

        if ($salle === null) {
            throw ValidationException::withMessages(['option_id' => 'On ne boit à la mare qu\'en fouillant une salle.']);
        }

        $mare = $quete->carte === null ? null : app(MoteurTerrain::class)->mareDeLaSalle($quete->carte, $salle);

        if ($mare === null) {
            throw ValidationException::withMessages(['option_id' => 'Il n\'y a pas de mare dans cette salle.']);
        }

        if ($quete->aFouille($salle, (int) $personnage->id)) {
            throw ValidationException::withMessages(['option_id' => 'Tu as déjà fouillé cette salle.']);
        }

        $avant = (int) $personnage->pv_body;

        if ($avant >= (int) $personnage->pv_body_max) {
            throw ValidationException::withMessages(['option_id' => 'Tu n\'as perdu aucun point de Body : la mare ne te rendrait rien.']);
        }

        $quete->marquerTresorFouille($salle, (int) $personnage->id);

        $personnage->update(['pv_body' => min((int) $personnage->pv_body_max, $avant + $mare['soin'])]);
        $apres = (int) $personnage->fresh()->pv_body;

        $payload = [
            'type' => 'boire_mare',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'salle' => $salle,
            'terrain' => $mare['nom'],
            'personnage' => ['id' => $personnage->id, 'nom' => $personnage->nom],
            'soin' => $apres - $avant,
            'pv_body_apres' => $apres,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * CHEMINÉE — *Healing Hearth* (First Light, livret de quêtes p. 7) : « When a
     * hero would draw a treasure card in a room containing a fireplace, they may
     * instead heal 1 Body point. »
     *
     * Même geste que `resoudreBoireALaMare()` : C'EST une fouille de trésor. Elle
     * dépense la fouille de CE héros dans CETTE salle (`marquerTresorFouille()`),
     * rend le point, et ne touche ni au deck (aucune carte, aucun piège ni errant
     * possible) ni au coffre désigné, que les compagnons ouvriront en fouillant.
     *
     * ⚠ Re-validée comme les autres choix du menu : une salle, une cheminée dans
     * cette salle POUR CE GROUPE (First Light), une fouille non encore dépensée, un
     * point réellement perdu. Le menu ne propose pas ce que ceci refusera.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /** MARCHÉ SOUTERRAIN (lot E2) : ouvrir, refermer, acheter, vendre — chaque geste revalidé contre les listes du menu. */
    private function resoudreEtal(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $souterrain = app(\App\Partie\Classique\MarcheSouterrain::class);
        if (! $souterrain->present($quete, $etat)) {
            throw ValidationException::withMessages(['option_id' => 'Le marché souterrain n\'est pas ici.']);
        }
        $type = (string) $option['type'];
        if (in_array($type, ['acheter_etal', 'vendre_etal'], true) && ! $souterrain->ouvert($etat)) {
            throw ValidationException::withMessages(['option_id' => 'L\'étal n\'est pas ouvert.']);
        }
        $payload = ['option_id' => $option['id'], 'personnage' => ['id' => $personnage->id, 'nom' => $personnage->nom]];
        if ($type === 'ouvrir_etal' || $type === 'fermer_etal') {
            $payload = $souterrain->basculer($etat, $type === 'ouvrir_etal') + $payload;
        } else {
            $fait = $type === 'acheter_etal'
                ? $souterrain->acheter($groupe, $personnage, (int) ($option['parametres']['objet_id'] ?? 0))
                : $souterrain->vendre($groupe, $personnage, (int) ($option['parametres']['inventaire_id'] ?? 0));
            if ($fait === null) {
                throw ValidationException::withMessages(['option_id' => $type === 'acheter_etal'
                    ? 'Cet achat n\'est pas possible (bourse ou sac).' : 'Cet objet ne se vend pas ici.']);
            }
            $payload = $fait + $payload;
        }
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** RÉCEPTACLE (lot E2) : l'objet jeté doit être dans la liste que le menu a offerte (`ReceptacleObjets::jetables()`). */
    private function resoudreJeterObjetQuete(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $fait = app(\App\Partie\Classique\ReceptacleObjets::class)->jeter($quete, $personnage, $etat, (int) ($option['parametres']['inventaire_id'] ?? 0));
        if ($fait === null) {
            throw ValidationException::withMessages(['option_id' => 'Cet objet ne se jette pas ici.']);
        }
        $payload = $fait + ['option_id' => $option['id']];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }


    private function resoudreFrapperPorte(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $vise = (array) ($option['parametres']['porte'] ?? []);
        $porte = collect($this->portes->portesAFrapperAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y))
            ->first(fn (array $c) => (int) $c['porte']['x'] === (int) ($vise['x'] ?? -1) && (int) $c['porte']['y'] === (int) ($vise['y'] ?? -1)
                && (string) ($c['porte']['cote'] ?? 'e') === (string) ($vise['cote'] ?? ''));
        if ($porte === null) {
            throw ValidationException::withMessages(['option_id' => 'Aucune porte à frapper à ta portée.']);
        }
        $payload = ['option_id' => $option['id'], ...app(\App\Partie\Classique\PortesSpeciales::class)->frapper($groupe, $quete, $personnage, (int) $porte['index'])];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** PLANQUE (mode classique, lot E2) : l'action de soin — le dé rouge (`Classique\Planque::lancer()`). */
    private function resoudreSoinPlanque(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $planque = app(\App\Partie\Classique\Planque::class);
        if (! $planque->soinDisponible($quete, $personnage, $etat)) {
            throw ValidationException::withMessages(['option_id' => 'Le soin de la planque n\'est pas disponible : une fois par quête, dans la planque, avec un point perdu.']);
        }
        $jet = $planque->lancer($quete, $personnage);
        $personnage->refresh();
        $payload = [
            'type' => 'soin_planque',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'personnage' => ['id' => $personnage->id, 'nom' => $personnage->nom],
            'jet' => $jet['jet'],
            ...($jet['applique'] !== null ? ['corps' => $jet['applique']['corps'], 'esprit' => $jet['applique']['esprit']] : ['a_repartir' => true]),
            'pv_body_apres' => (int) $personnage->pv_body,
            'pv_mind_apres' => (int) $personnage->pv_mind,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** PLANQUE (lot E2) : la répartition choisie, revalidée contre la liste publiée (`Planque::repartitions()`). */
    private function resoudreRepartirPlanque(Groupe $groupe, Quete $quete, Personnage $personnage, array $option, array $parametres, array $acteur): array
    {
        $choix = app(\App\Partie\Classique\Planque::class)->repartir($quete, $personnage, (int) ($parametres['corps'] ?? $option['parametres']['corps'] ?? -1));
        if ($choix === null) {
            throw ValidationException::withMessages(['option_id' => 'Cette répartition n\'est pas possible.']);
        }
        $personnage->refresh();
        $payload = [
            'type' => 'repartir_planque',
            'option_id' => $option['id'],
            'personnage' => ['id' => $personnage->id, 'nom' => $personnage->nom],
            'jet' => $choix['jet'], 'corps' => $choix['corps'], 'esprit' => $choix['esprit'],
            'pv_body_apres' => (int) $personnage->pv_body,
            'pv_mind_apres' => (int) $personnage->pv_mind,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    private function resoudreSoinCheminee(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $acteur,
    ): array {
        $salle = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);

        if ($salle === null) {
            throw ValidationException::withMessages(['option_id' => 'On ne se réchauffe à la cheminée qu\'en fouillant une salle.']);
        }

        if (! app(MoteurCheminee::class)->reconforte($quete, $salle)) {
            throw ValidationException::withMessages(['option_id' => 'Il n\'y a pas de cheminée dans cette salle.']);
        }

        if ($quete->aFouille($salle, (int) $personnage->id)) {
            throw ValidationException::withMessages(['option_id' => 'Tu as déjà fouillé cette salle.']);
        }

        $avant = (int) $personnage->pv_body;

        if ($avant >= (int) $personnage->pv_body_max) {
            throw ValidationException::withMessages(['option_id' => 'Tu n\'as perdu aucun point de Body : la cheminée ne te rendrait rien.']);
        }

        $quete->marquerTresorFouille($salle, (int) $personnage->id);

        $personnage->update(['pv_body' => min((int) $personnage->pv_body_max, $avant + MoteurCheminee::SOIN)]);
        $apres = (int) $personnage->fresh()->pv_body;

        $payload = [
            'type' => 'soin_cheminee',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'salle' => $salle,
            'personnage' => ['id' => $personnage->id, 'nom' => $personnage->nom],
            'soin' => $apres - $avant,
            'pv_body_apres' => $apres,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * SIXIÈME SENS (Explorateur) — « Once per turn, when you draw a hazard card
     * from the treasure deck, you may return that card to the bottom of the
     * deck and draw a new card. »
     *
     * « Hazard » = le PIÈGE, et lui seul. Décision de René (2026-10-10) : le
     * monstre errant est un « wandering monster », une autre catégorie de la
     * table (les livrets les distinguent). Un errant tiré reste tiré : il ne se
     * repioche pas, et la capacité n'est pas dépensée. Remettre la carte sous le
     * paquet ne demande rien —
     * `Quete::piocherCarte()` le fait déjà pour un piège ou un errant (« Return this
     * card to the bottom of the deck », `DeckFouille::SORT_PAR_ISSUE`) ; repiocher
     * suffit donc.
     *
     * ⚠ « You MAY » est ici résolu AUTOMATIQUEMENT, et c'est assumé : la carte
     * écartée est strictement mauvaise, la question n'a qu'une réponse
     * rationnelle. Demander au joueur coûterait un aller-retour HTTP au milieu
     * de la résolution d'une action pour un choix qui n'en est pas un.
     *
     * UN SEUL POINT DE PASSAGE pour la fouille de SALLE (deck de la quête) et la
     * fouille de MOBILIER (table propre au meuble) : l'appelant ne fournit que le
     * geste de tirer (`$tirer`, appelé une fois, deux si la carte est un piège
     * ET que la capacité est disponible) ; la condition, la dépense du compteur
     * et l'annonce vivent ICI et nulle part ailleurs
     * (`CapacitesExplorateurTest` le scelle, comportement ET sources).
     *
     * @param  \Closure(): array<string, mixed>  $tirer
     * @return array{0: array<string, mixed>, 1: string|null} carte retenue, issue écartée
     */
    private function piocherAvecSixiemeSens(Personnage $personnage, EtatPersonnageQuete $etat, \Closure $tirer): array
    {
        $carte = $tirer();
        $piege = (string) ($carte['issue'] ?? '') === 'piege';

        if (! $piege || ! $this->capacites->disponible($personnage, $etat, 'repiocher_carte_piege')) {
            return [$carte, null];
        }

        $noeud = $this->capacites->noeud($personnage, 'repiocher_carte_piege');
        $this->capacites->consommer($personnage, $etat, 'repiocher_carte_piege');

        // Un talent qui s'active tout seul se VOIT (2026-09-25).
        if ($noeud !== null) {
            $this->annonces->annoncer($personnage, $noeud, 'repioche une carte de piège');
        }

        return [$tirer(), (string) $carte['issue']];
    }

    /**
     * FLAIR DU PISTEUR (explorateur·Traque, pouvoir final, lot B, 2026-10-23) : une fouille négative se refait.
     *
     * UN SEUL POINT DE PASSAGE, comme `piocherAvecSixiemeSens()` dont il reprend le patron : la fouille de SALLE
     * et celle de MOBILIER tirent ici, et la règle (qui est négatif, qui refait, combien de fois) ne vit qu'ici.
     * Le Sixième sens s'applique d'abord — c'est un tirage — puis le Flair juge la carte qui reste.
     *
     * @param  \Closure(): array<string, mixed>  $tirer
     * @return array{0: array<string, mixed>, 1: string|null} carte retenue, issue écartée par le Sixième sens
     */
    private function piocherAvecFlair(Personnage $personnage, EtatPersonnageQuete $etat, \Closure $tirer): array
    {
        [$carte, $ecartee] = $this->piocherAvecSixiemeSens($personnage, $etat, $tirer);
        [$carte, $ecarteeReprise] = $this->refaireSiNegative($personnage, $etat, $carte, $tirer);

        return [$carte, $ecartee ?? $ecarteeReprise];
    }

    /**
     * TRÉSOR CACHÉ (explorateur·Butin, pouvoir final, lot B, 2026-10-23) : deux cartes du paquet, la meilleure
     * gardée selon l'ordre FIXE de `DeckFouille::choisirTresorCache()`, l'autre repassée sous le paquet. Une
     * fois par quête (le compteur est consommé ici, une fois les deux tirages faits).
     *
     * @param  \Closure(): array<string, mixed>  $tirer
     * @return array{0: array<string, mixed>, 1: string|null} carte gardée, issue écartée par le Sixième sens
     */
    private function tirerTresorCache(Personnage $personnage, EtatPersonnageQuete $etat, Quete $quete, \Closure $tirer): array
    {
        [$premiere, $ecartee] = $this->piocherAvecSixiemeSens($personnage, $etat, $tirer);
        [$seconde, $ecarteeSeconde] = $this->piocherAvecSixiemeSens($personnage, $etat, $tirer);

        [$gardee, $autre] = DeckFouille::choisirTresorCache($premiere, $seconde);

        // L'autre carte retourne sous le paquet. Une carte REMISE (monstre errant, piège) y est déjà remontée au
        // tirage : la repousser la doublerait. Une carte RETIRÉE (or, potion, objet, rien) sort du paquet : on la repose.
        if (empty($autre['deck_vide']) && DeckFouille::sortDe($autre) === DeckFouille::RETIREE_DU_PAQUET) {
            $quete->remettreSousLePaquet($autre);
        }

        $this->talents->consommer($personnage, $etat, 'fouille_meilleure_carte');

        // Flair : la carte GARDÉE, si elle est négative, se refait une fois — elle est alors la première carte de la fouille.
        [$gardee, $ecarteeReprise] = $this->refaireSiNegative($personnage, $etat, $gardee, $tirer);

        return [$gardee, $ecartee ?? $ecarteeSeconde ?? $ecarteeReprise];
    }

    /**
     * Une carte NÉGATIVE tirée par un héros au Flair du pisteur est ANNULÉE — son effet ne se joue pas — et la
     * fouille est refaite UNE fois, la reprise étant gardée quelle qu'elle soit (chantier, 2026-10-23).
     *
     * @param  array<string, mixed>  $carte
     * @param  \Closure(): array<string, mixed>  $tirer
     * @return array{0: array<string, mixed>, 1: string|null} carte retenue, issue écartée par le Sixième sens de la reprise
     */
    private function refaireSiNegative(Personnage $personnage, EtatPersonnageQuete $etat, array $carte, \Closure $tirer): array
    {
        if (! $this->fouilleNegative($carte) || ! $this->talents->a($personnage, 'refaire_fouille_negative')) {
            return [$carte, null];
        }

        $noeud = $this->talents->noeud($personnage, 'refaire_fouille_negative');
        $annulee = (string) ($carte['issue'] ?? 'rien');

        [$reprise, $ecartee] = $this->piocherAvecSixiemeSens($personnage, $etat, $tirer);

        // Un effet automatique que rien n'annonce est injouable : le fil dit ce qui a été écarté.
        if ($noeud !== null) {
            $this->annonces->annoncer($personnage, $noeud, 'la fouille est refaite ('.$this->libelleEcartee($annulee).' écarté)');
        }

        return [$reprise, $ecartee];
    }

    /**
     * Le prédicat de NÉGATIVITÉ d'une carte de fouille, lu par le Flair et par rien d'autre : `rien`, `piege` et
     * `errant` le sont par nature ; un trésor dont l'objet n'existe pas au catalogue (`objet_indisponible`) aussi.
     *
     * @param  array<string, mixed>  $carte
     */
    private function fouilleNegative(array $carte): bool
    {
        $issue = (string) ($carte['issue'] ?? 'rien');

        if (in_array($issue, ['rien', 'piege', 'errant'], true)) {
            return true;
        }

        if (in_array($issue, ['potion', 'artefact', 'objet'], true)) {
            return Objet::find((int) ($carte['objet_id'] ?? 0)) === null;
        }

        return false;
    }

    /** Le nom d'une issue écartée, tel que le fil le dit. */
    private function libelleEcartee(string $issue): string
    {
        return match ($issue) {
            'piege' => 'piège',
            'errant' => 'monstre errant',
            'rien' => 'rien',
            default => 'objet introuvable',
        };
    }

    /**
     * Applique le butin d'une carte de fouille (deck ou coffre) et complète le
     * payload : or au pot commun, objet au fouilleur, errant sur le plateau,
     * piège déclenché.
     *
     * Partagé par la fouille de SALLE et celle du MOBILIER — deux entrées, un
     * seul barème : les laisser diverger, c'est se retrouver avec deux tables
     * de trésor à maintenir.
     *
     * @param  array<string, mixed>  $carte
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    /**
     * *Trésor sans Péril* : le héros pioche dans le deck de fouille en laissant
     * passer les errants et les pièges, et s'arrête au premier gain.
     *
     * ⚠ Ce n'est PAS une fouille de salle : le parchemin ne consomme ni
     * `quetes.tresors_fouilles` ni la fouille du héros dans cette pièce. Sa
     * carte parle du DECK, pas de la salle — et l'entrée du menu est « Lire un
     * parchemin », pas « Fouiller ».
     *
     * ⚠ Une carte ignorée suit la règle de `piocherCarte()` (`DeckFouille::SORT_PAR_ISSUE`) :
     * un piège ou un errant repart SOUS le paquet, le reste en sort pour la quête.
     * La court-circuiter ici en aurait fait deux vérités. Un errant écarté n'est pas
     * un errant détruit.
     *
     * ⚠ `duDeck: true` — le *Chasseur de trésor* de l'Explorateur ajoute 25 po
     * « whenever you draw a card from the TREASURE DECK that rewards you with
     * gold ». Le parchemin y pioche vraiment : lui refuser le bonus aurait été
     * un écart silencieux à sa carte à lui.
     *
     * ⚠ La boucle est BORNÉE par la taille du paquet. Le deck officiel ne
     * contient que quatre issues — trésor, potion, piège, errant — donc elle
     * s'arrête toujours ; mais un gabarit pourrait n'offrir que du `rien`, et
     * un « until » sans garde est une boucle infinie qui attend son jour.
     *
     * @return array<string, mixed>
     */
    private function piocherSansPeril(Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat): array
    {
        $groupe = $quete->groupe;
        $ignorees = [];
        $tirages = max(1, count($quete->deckFouille()));

        for ($i = 0; $i < $tirages; $i++) {
            $carte = $this->deck->piocher($quete->fresh());
            $issue = (string) ($carte['issue'] ?? 'rien');

            if (in_array($issue, [self::ISSUE_ERRANT, self::ISSUE_PIEGE], true)) {
                $ignorees[] = $issue;

                continue;
            }

            if (! in_array($issue, [self::ISSUE_TRESOR, self::ISSUE_POTION], true)) {
                continue; // « until they pick a card showing gold, a potion, gems, or jewels »
            }

            return $this->appliquerButin(
                $carte,
                ['sans_peril' => true, 'cartes_ignorees' => $ignorees],
                $groupe, $quete->fresh(), $personnage, $etat,
            );
        }

        // Aucun gain dans tout le paquet : le parchemin est brûlé pour rien, et
        // il vaut mieux le dire que de rendre un compte rendu vide.
        return ['sans_peril' => true, 'cartes_ignorees' => $ignorees, 'issue' => 'rien'];
    }

    /**
     * LE SURGISSEMENT DES MONSTRES ERRANTS de la quête autour de ce héros — un seul endroit, pour la carte « monstre
     * errant » de la fouille ET le piège à monstre errant (lot E2, F5815 p. 6 : « The monster or monsters listed as
     * Wandering Monsters for that quest appear on any square or squares adjacent to the hero or as close as possible. The
     * monsters immediately attack »). Rend le fragment de résultat : `monstre`, `monstres?`, `frappe_errant?`,
     * `frappes_errants?`, `defi_en_attente?` — ou `issue: rien` et `errant_indisponible` quand rien ne sort.
     *
     * @return array<string, mixed>
     */
    public function surgissementErrant(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat): array
    {
        // LE TOUR D'UNE FIGURE POSÉE (lot E2, *Wizards of Morcar* q. 9 : « Take a turn with one of the Sorcerers (only if
        // available) ») : la figure désignée encore debout et sur le plateau la plus proche du fouilleur joue son tour, tout de
        // suite ; aucune n'est disponible, rien ne se passe.
        $tourDe = $quete->estConstruite() ? data_get($quete->documentConstruit(), 'monstre_errant.tour_de') : null;
        if (is_array($tourDe)) {
            $poses = \App\Partie\Classique\NotesDeQuete::figuresPosees($quete);
            $figure = collect($tourDe)->map(fn ($i) => $poses[(int) $i] ?? null)
                ->filter(fn (?InstanceMonstre $m) => $m !== null && $m->etat === 'actif' && $m->revele && $m->position_x !== null)
                ->sortBy(fn (InstanceMonstre $m) => abs((int) $m->position_x - (int) $etat->position_x) + abs((int) $m->position_y - (int) $etat->position_y))
                ->first();
            if ($figure === null) {
                return ['issue' => 'rien', 'errant_indisponible' => true, 'errant_raison' => 'figure_absente'];
            }
            $cibles = $this->ciblesDesMonstres($quete);
            $action = $cibles->isNotEmpty() ? $this->jouerMonstre($groupe, $quete, $figure->load('monstre'), $cibles) : null;
            foreach (($action['type'] ?? null) === 'actions_composites' ? (array) $action['actions'] : array_filter([$action]) as $geste) {
                app(TamponAnnonces::class)->annoncer($groupe, $geste, ['type' => 'monstre', 'id' => $figure->id, 'nom' => $figure->nomAffiche()]);
            }

            return ['tour_errant' => ['monstre' => $figure->nomAffiche(), 'instance_id' => (int) $figure->id]];
        }

        // SPAWNLING (lot E2, *Jungles of Delthrak*) : « place a Spawnling tile on the triggering hero's card. The hero's turn
        // immediately ends » — un errant qui s'accroche ne se pose pas, il devient des jetons (`Classique\Rejetons`).
        $pose = app(MonstreErrant::class)->poseDeLaQuete($quete);
        if ($pose !== null && \App\Partie\Classique\Rejetons::errantQuiSAccroche($quete, $pose['monstre'])) {
            return ['rejetons' => app(\App\Partie\Classique\Rejetons::class)->poser($personnage, $etat, (int) $pose['nombre'])];
        }

        $payload = [];
        $sortis = $this->spawnErrant($quete, $etat);
        $errant = $sortis[0] ?? null;

        if ($errant === null) {
            // Budget errant épuisé / bestiaire indisponible : rien ne sort.
            $payload['issue'] = 'rien';
            $payload['errant_indisponible'] = true;
            // LA RAISON, dite au fil (lot E4, remarque 7) : pas de figure au bestiaire de la quête, ou pas une case libre près du fouilleur.
            $payload['errant_raison'] = app(MonstreErrant::class)->poseDeLaQuete($quete) === null ? 'bestiaire' : 'pas_de_case';
        } else {
            // PLUSIEURS figures (mode classique, lot E1) : toutes publiées ; la première reste `monstre`.
            if (count($sortis) > 1) {
                $payload['monstres'] = array_map(fn (InstanceMonstre $m) => [
                    'instance_id' => $m->id,
                    'nom' => $m->nomAffiche(),
                    'x' => (int) $m->position_x,
                    'y' => (int) $m->position_y,
                ], $sortis);
            }
            $payload['monstre'] = [
                'instance_id' => $errant->id,
                'nom' => $errant->nomAffiche(),
                'x' => (int) $errant->position_x,
                'y' => (int) $errant->position_y,
            ];

            // La carte 2024 (*Wandering Monster*) : « The monster immediately
            // attacks. » Due au fouilleur seulement si la bête est au contact de
            // lui — les huit voisines comptent (adjacent OU diagonal).
            $auContact = $this->heroAuContact($errant, (int) $etat->position_x, (int) $etat->position_y, true);

            // DÉFI DU CHEVALIER : « when a Wandering Monster is revealed in
            // the SAME ROOM as you ». On propose au Chevalier de détourner
            // la bête sur lui — le seul déclencheur de réaction qui ne soit
            // pas un coup encaissé.
            $defi = $this->reactions->proposerDefi(
                $errant, $personnage, $this->herosDeLaSalle($quete, $etat, $personnage),
                frappeDuSurgissement: $auContact,
            );

            if ($defi) {
                // Un défi attend sa réponse, et la frappe du surgissement attend avec
                // lui : la donner maintenant doublerait un coup que le Chevalier peut
                // encore détourner. Elle part à la réponse (`MoteurReactions`), et la
                // bête ne joue pas au tour des monstres d'ici là (`phaseMonstres()`).
                if ($auContact) {
                    $payload['defi_en_attente'] = true;
                }
            } else {
                $frappe = $this->frappeDuSurgissement($groupe, $errant, $etat);

                if ($frappe !== null) {
                    $payload['frappe_errant'] = $frappe;
                }
            }

            // Les SUIVANTES (lot E1) : chacune frappe aussitôt si elle touche le fouilleur (même règle des huit
            // voisines) ; posées plus loin, elles joueront au tour des monstres. Le défi du Chevalier ne vise que
            // la première.
            $frappes = [];
            foreach (array_slice($sortis, 1) as $suivante) {
                // Contact et héros debout : décidés par `frappeDuSurgissement()`, sur l'état relu après le coup précédent.
                $frappe = $this->frappeDuSurgissement($groupe, $suivante, $etat->refresh());
                if ($frappe !== null) {
                    $frappes[] = $frappe;
                }
            }
            if ($frappes !== []) {
                $payload['frappes_errants'] = $frappes;
            }
        }

        return $payload;
    }

    /**
     * *Treasure Horde* (Spells of Detection, 2026-10-06) : « draw 3 treasure
     * cards. You may shuffle any of the drawn cards back into the treasure
     * deck and keep the rest. »
     *
     * ⚠ PAS *Trésor sans Péril* : celui-ci pioche JUSQU'À un gain en ignorant
     * les dangers (boucle bornée par le paquet) ; Treasure Horde pioche
     * EXACTEMENT TROIS cartes et peut très bien ne RIEN garder si les trois
     * sont des dangers — la carte ne promet pas un gain, elle promet trois
     * chances.
     *
     * ⚠ « You MAY shuffle back » est résolu AUTOMATIQUEMENT, comme
     * `piocherAvecSixiemeSens` : une carte « piège »/« errant »/« rien »
     * n'a qu'une réponse rationnelle (la remettre) — `Quete::piocherCarte()` remet
     * déjà SOUS le paquet un piège ou un errant (`DeckFouille::SORT_PAR_ISSUE`) ;
     * un « rien » en sort, ce qui ne coûte rien (ce n'est pas une carte officielle,
     * le paquet de base n'en a pas).
     *
     * ⚠ PAS une fouille de SALLE : aucun piège remis n'est déclenché, aucun
     * errant remis n'apparaît — seules les cartes GARDÉES passent par
     * `appliquerButin()`, la même table que la fouille et le mobilier.
     *
     * @return array<string, mixed>
     */
    private function piocherTresorConvoite(Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat): array
    {
        $groupe = $quete->groupe;
        $gardees = [];
        $remises = [];

        for ($i = 0; $i < 3; $i++) {
            $carte = $this->deck->piocher($quete->fresh());
            $issue = (string) ($carte['issue'] ?? 'rien');

            if (in_array($issue, [self::ISSUE_ERRANT, self::ISSUE_PIEGE, 'rien'], true)) {
                $remises[] = $issue;

                continue;
            }

            $gardees[] = $this->appliquerButin($carte, [], $groupe, $quete->fresh(), $personnage, $etat);
        }

        return [
            'tresor_convoite' => true,
            'cartes_gardees' => $gardees,
            'cartes_remises' => $remises,
        ];
    }

    private function appliquerButin(
        array $carte,
        array $payload,
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        bool $duDeck = true,
    ): array {
        $issue = (string) ($carte['issue'] ?? 'rien');
        $payload['issue'] = $issue;

        // ⚠ `deck_restant` ne se publie QUE pour une carte réellement tirée du
        // deck. Un meuble tire dans sa propre table depuis le 2026-08-17 : lui
        // annoncer un décompte de deck apprenait au joueur quelque chose de
        // faux — la bibliothèque qu'il vient de fouiller n'y a pas touché.
        if ($duDeck) {
            $payload['deck_restant'] = count($quete->deckFouille());
        }

        foreach (['coffre', 'deck_vide'] as $drapeau) {
            if (! empty($carte[$drapeau])) {
                $payload[$drapeau] = true;
            }
        }

        if ($issue === 'tresor') {
            $or = max(0, (int) ($carte['or'] ?? 0));

            // CHASSEUR DE TRÉSOR (Explorateur) — « Whenever you draw a card
            // from the TREASURE DECK that rewards you with gold coins, you find
            // an additional 25 gold coins. »
            //
            // ⚠ Le deck seulement : un coffre ne consomme aucune carte, son or
            // n'en vient donc pas. Et l'or trouvé va au pot COMMUN en campagne
            // — l'Explorateur enrichit le groupe, pas sa bourse — ou à la
            // bourse de CELUI QUI FOUILLE en classique : `Bourses::verser()`
            // tranche, jamais ce site.
            $bonus = $or > 0 && empty($carte['coffre'])
                ? (int) ($this->capacites->noeud($personnage, 'bonus_or_tresor')?->effet['valeur'] ?? 0)
                : 0;

            app(Bourses::class)->verser($groupe, $or + $bonus, $personnage);
            $payload['or'] = $or + $bonus;

            if ($bonus > 0) {
                $payload['bonus_or_tresor'] = $bonus;

                // Un talent qui s'active tout seul se VOIT (2026-09-25).
                $noeudTresor = $this->capacites->noeud($personnage, 'bonus_or_tresor');

                if ($noeudTresor !== null) {
                    $this->annonces->annoncer($personnage, $noeudTresor, "+{$bonus} pièces d'or");
                }
            }
        } elseif ($issue === 'potion' || $issue === 'artefact' || $issue === 'objet') {
            $payload = [...$payload, ...$this->remettreButin($carte, $personnage, $issue)];
        } elseif ($issue === 'monstre') {
            // CERCUEIL (`MobilierSeeder`, Tombeau) : une créature morte-vivante en sort. Même payload que l'errant
            // (`monstre` : instance, nom, case) — l'annonce et la scène la lisent telle quelle.
            $cree = $this->spawnDuTombeau($quete, $etat, (string) ($carte['monstre'] ?? ''));

            if ($cree === null) {
                $payload['issue'] = 'rien';
                $payload['monstre_indisponible'] = true;
            } else {
                $payload['monstre'] = [
                    'instance_id' => $cree->id,
                    'nom' => $cree->nomAffiche(),
                    'x' => (int) $cree->position_x,
                    'y' => (int) $cree->position_y,
                ];
            }
        } elseif ($issue === 'errant' && \App\Partie\Classique\ActivationSalles::actif($quete)
            && app(\App\Partie\Classique\ActivationSalles::class)->aUneSalleAPortee($quete)) {
            // ACTIVATION DES SALLES (lot E2, F9528 q. 10) : « If a wandering monster card is drawn, Zargon may activate one room. »
            // « May » : aucune salle cachée habitée à portée (`ActivationSalles::PORTEE`), la carte reste un monstre errant
            // (branche suivante, René, 2026-11-26).
            $payload['salles_activees'] = app(\App\Partie\Classique\ActivationSalles::class)->activer($quete, 1);
        } elseif ($issue === 'errant') {
            // Le surgissement — un seul endroit, partagé avec le piège à monstre errant (lot E2) : `surgissementErrant()`.
            $payload = [...$payload, ...$this->surgissementErrant($groupe, $quete, $personnage, $etat)];
        } elseif ($issue === 'piege' && isset($carte['variante'])) {
            // CARTE « HAZARD! » du deck (variante `fleches` / `trou`) : 1 PV, le
            // tour s'arrête, ni jet ni poison — ce que dit la carte, et rien de
            // plus. Ni le piège NOMMÉ d'un meuble ni le piège de coffre ne
            // passent par cette branche (ils n'ont pas de variante).
            $payload['declenchement'] = $this->pieges->declencherCarteHazard(
                $groupe, $personnage, $etat, (string) $carte['variante'], narrer: false,
            );
        } elseif ($issue === 'piege') {
            // Le meuble peut NOMMER son piège (aiguille du tombeau, fiole de
            // l'établi) ; le deck, lui, n'a que le piège de coffre. Repli sur
            // celui-ci, puis sur n'importe lequel : un catalogue incomplet ne
            // doit pas faire échouer une fouille.
            $piege = Piege::query()->where('nom', (string) ($carte['piege'] ?? 'Piège de coffre'))->first()
                ?? Piege::query()->where('nom', 'Piège de coffre')->first()
                ?? Piege::query()->orderBy('id')->first();
            // narrer: false — ChoixController dispatche déjà la narration de
            // l'action ; sans ça le coffre piégé en produisait deux.
            $payload['declenchement'] = $this->pieges->declencherEphemere(
                $groupe, $personnage, $etat, $piege, 'fouille_tresor', narrer: false,
            );
        }

        return $payload;
    }

    /**
     * REPOUSSER un ennemi d'une case, sur un jet de Body (René, 2026-08-24).
     *
     * ⚠ La difficulté est les PV de Body du CATALOGUE — jamais les PV courants
     * (un boss blessé n'est pas plus facile à bousculer), jamais `pvBodyMax()`
     * (les boss sont adaptés à la taille du groupe), jamais le nom affiché (que
     * l'habillage IA rebaptise). Elle est ensuite plafonnée au meilleur Body du
     * groupe : bousculer un Seigneur ogre devient improbable, plus impossible.
     *
     * ⚠ La poussée ne DÉCLENCHE AUCUN PIÈGE sous la créature :
     * `MoteurPieges::declencher()` prend un `Personnage`, et « une créature sur
     * un piège est une embuscade, pas un bug ». Pousser un monstre sur une fosse
     * ne le fait donc pas tomber — ce serait une règle neuve, pas un effet de
     * bord à récolter.
     *
     * ⚠ Une tentative par héros et par monstre (`habillage.repousse_par`) : on
     * ne pousse pas la même bête en boucle jusqu'à ce que les dés cèdent.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudrePoussee(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        array $option,
        array $parametres,
        array $acteur,
    ): array {
        $instance = $quete->instancesMonstres()
            ->whereKey((int) ($option['parametres']['instance_id'] ?? 0))
            ->where('etat', 'actif')->where('revele', true)
            ->with('monstre')
            ->first();

        if ($instance === null || $instance->position_x === null) {
            throw ValidationException::withMessages(['option_id' => 'Cette créature n\'est plus là.']);
        }

        $px = (int) $etat->position_x;
        $py = (int) $etat->position_y;
        $ix = (int) $instance->position_x;
        $iy = (int) $instance->position_y;

        // Contact par TOUTE l'emprise (la même règle que le menu, `MenuMoteur::ciblesRepoussables()`).
        if (! $instance->touche($px, $py)) {
            throw ValidationException::withMessages(['option_id' => 'La créature n\'est plus à votre contact.']);
        }

        // Une figure IMMOBILE ne bouge pas, donc ne se repousse pas (`carte-donjon.md` §2.12 quater).
        if ($instance->monstre->estImmobile()) {
            throw ValidationException::withMessages(['option_id' => 'Cette créature ne bouge pas : rien à repousser.']);
        }

        $deja = array_map('intval', (array) data_get($instance->habillage, 'repousse_par', []));

        if (in_array((int) $personnage->id, $deja, true)) {
            throw ValidationException::withMessages(['option_id' => 'Vous avez déjà tenté de repousser cette créature.']);
        }

        // La tentative est dépensée quoi qu'il arrive.
        $habillage = $instance->habillage ?? [];
        $habillage['repousse_par'] = array_values(array_unique([...$deja, (int) $personnage->id]));
        $instance->update(['habillage' => $habillage]);

        $difficulte = DifficulteBody::plafonnee($quete, (int) $instance->monstre->pv_body);
        $body = $this->desDeBody($personnage);
        $resultat = (new JetCompetence($this->des))->resoudre($body['des'], $difficulte);

        $payload = [
            'type' => 'poussee',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'cible' => ['instance_id' => (int) $instance->id, 'nom' => $instance->nomAffiche()],
            'jet' => [
                'attribut' => 'body',
                'difficulte' => $difficulte,
                'des_lances' => $body['des'],
                ...($body['modificateurs'] !== [] ? ['modificateurs' => $body['modificateurs']] : []),
                'succes' => $resultat->succes,
                'issue' => $resultat->issue->value,
                'faces' => array_map(fn ($face) => $face->value, $resultat->faces),
            ],
            'repoussee' => false,
            // POURQUOI la figure ne recule pas — le fil l'écrit à partir de ce résultat
            // (2026-10-17) : `jet_rate` (le jet n'atteint pas le requis, `jet.issue` dit
            // s'il s'agit d'un « raté de peu ») ; `case_bloquee` (jet réussi, mais la case
            // de recul est prise). `null` quand la figure recule.
            'motif' => 'jet_rate',
        ];

        if ($resultat->estReussi()) {
            // Le recul est relu ici, comme dans le menu : un jet réussi ne déplace JAMAIS une
            // figure sur une case occupée ou hors plateau (`Poussee::reculLibre()`).
            if (Poussee::reculLibre($quete, $instance, $px, $py)) {
                $vers = ['x' => $ix + ($ix - $px), 'y' => $iy + ($iy - $py)];
                $instance->update(['position_x' => $vers['x'], 'position_y' => $vers['y']]);

                $this->mouvementsAnime[] = [
                    'type' => 'monstre',
                    'id' => (int) $instance->id,
                    'depart' => ['x' => $ix, 'y' => $iy],
                    'chemin' => [$vers],
                ];

                $payload['repoussee'] = true;
                $payload['motif'] = null;
                $payload['vers'] = $vers;
            } else {
                $payload['motif'] = 'case_bloquee';
            }
        }

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * Applique l'effet d'une ÉPREUVE réussie (2026-08-24).
     *
     * Les six mécaniques sont déclarées dans `App\Engine\MotsClesEpreuve`, qui
     * en nomme le lecteur — celui-ci pour cinq d'entre elles, `MoteurPieges`
     * pour la sixième. Un test vérifie le registre dans les deux sens ET que le
     * lecteur déclaré nomme bien la clé : une épreuve dont l'effet ne serait
     * appliqué nulle part est exactement la décoration que le projet retire.
     *
     * ⚠ L'or NE PASSE PAS par `appliquerButin()`, bien que le geste soit le
     * même : le *Chasseur de trésor* de l'Explorateur ajoute 25 pièces « chaque
     * fois qu'une CARTE DE FOUILLE t'en rapporte », et une épreuve n'est pas une
     * carte. Le faire transiter par là lui aurait accordé un bonus que sa carte
     * ne promet pas.
     *
     * @return array<string, mixed> clés fusionnées dans le payload du jet
     */
    private function resoudreEpreuve(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        int $index,
        bool $succes,
    ): array {
        $entree = ($quete->carte->grille['epreuves'] ?? [])[$index] ?? null;

        if ($entree === null) {
            return [];
        }

        $type = Epreuve::find((int) ($entree['epreuve_id'] ?? 0));

        if ($type === null) {
            return [];
        }

        $effet = (array) $type->effet;
        $valeur = (int) ($effet['valeur'] ?? 0);
        $mecanique = (string) ($effet['mecanique'] ?? '');

        // ⚠ L'ORACLE est la SEULE des sept mécaniques à produire un effet sur
        // L'ÉCHEC autant que sur la réussite (Bénédiction / Malédiction) —
        // voir `App\Engine\MotsClesEpreuve::MECANIQUES['oracle']`. Elle sort
        // donc du `match` ci-dessous, qui reste gardé par `$succes` pour les
        // six autres, exactement comme avant ce lot.
        if ($mecanique === 'oracle') {
            return $this->epreuveOracle($personnage, $succes);
        }

        if (! $succes) {
            return [];
        }

        // Butin physique pris : l'épreuve se ferme POUR TOUS (`MoteurEpreuves::estEpuisee()`).
        if (in_array($mecanique, MoteurEpreuves::MECANIQUES_BUTIN_UNIQUE, true)) {
            $this->epreuves->epuiser($quete->carte, $index);
        }

        return match ($mecanique) {
            'or' => $this->epreuveOr($groupe, $personnage, $valeur),
            'objet' => $this->epreuveObjet($personnage, ['consommable']),
            'parchemin' => $this->epreuveParchemin($quete, $personnage),
            'soin_groupe' => $this->epreuveSoinGroupe($quete, $valeur),
            'retire_condition' => $this->epreuveRetireCondition($personnage),
            'desarme_pieges_salle' => $this->epreuveDesarmeSalle($quete, (int) ($entree['salle'] ?? -1)),
            default => [],
        };
    }

    /**
     * L'ÉPREUVE DE L'ORACLE (First Light, FL-Q p. 6, lot C) : réussie →
     * Bénédiction de l'Oracle, ratée → Malédiction de l'Oracle (jeton Mark of
     * Zargon). Les deux sont des états DURABLES écrits par `MoteurOracle`,
     * jamais recalculés ici.
     *
     * ⚠ NOTRE arbitrage, écrit comme tel (la carte ne le précise pas) :
     * l'attribut testé est MIND, contexte `social_peur` (faire face au
     * jugement de l'Oracle), difficulté 3 — un jet plus dur que la moyenne
     * des épreuves, à la mesure de l'enjeu (bénédiction OU malédiction).
     */
    private function epreuveOracle(Personnage $personnage, bool $succes): array
    {
        if ($succes) {
            $this->oracle->accorderBenediction($personnage);

            return ['oracle' => 'benediction'];
        }

        $this->oracle->accorderMalediction($personnage);

        return ['oracle' => 'malediction'];
    }

    /** Or versé par `Bourses` : à la bourse COMMUNE en campagne (M3), à celle du héros qui réussit en classique. */
    private function epreuveOr(Groupe $groupe, Personnage $personnage, int $valeur): array
    {
        $or = max(0, $valeur);
        app(Bourses::class)->verser($groupe, $or, $personnage);

        return ['or' => $or];
    }

    /**
     * Une pièce du catalogue, TIRÉE UNIFORMÉMENT, remise au héros qui a réussi —
     * la mécanique `objet` (consommable). Le parchemin ne passe PAS ici : il suit
     * la courbe de rareté (`epreuveParchemin()`).
     *
     * ⚠ Sac plein : on remet QUAND MÊME, en dépassement (`sac_deborde`) — même
     * règle que le coffre d'artefact. Refuser la trouvaille la perdrait pour de
     * bon, et le héros régularise en équipant ou en donnant.
     *
     * @param  list<string>  $categories
     */
    private function epreuveObjet(Personnage $personnage, array $categories): array
    {
        $objet = Objet::query()
            ->whereIn('categorie', $categories)
            ->where('rarete', '!=', 'unique')
            ->inRandomOrder()
            ->first();

        if ($objet === null) {
            return ['objet_indisponible' => true];
        }

        return $this->remettreButin(['objet_id' => $objet->id], $personnage, 'objet');
    }

    /**
     * Le GRIMOIRE À DEMI CALCINÉ (`parchemin`) : un parchemin tiré par la MÊME
     * courbe que le mobilier — la rareté d'abord, pondérée par le niveau moyen des
     * héros engagés, puis le sort uniformément dans cette rareté (`TirageButin`).
     * Décision de René, 2026-10-16 : l'épreuve tirait uniformément dans toute la
     * catégorie, et un groupe de niveau 1 tombait sur un sort de difficulté 3
     * (rare) bien plus souvent que la courbe ne le permet.
     *
     * ⚠ Le talent « Œil du prix » n'entre PAS ici : il ne décale que le butin du
     * MOBILIER que son porteur fouille (`resoudreFouilleMobilier()`), jamais une épreuve.
     *
     * ⚠ Un parchemin BOÎTÉ ne sort que sous son thème (les parchemins modifiés de
     * Prophecy of Telor, 2026-10-29) : même prédicat que l'étal et les artefacts
     * (`DeckFouille::choisirArtefact()`), `boite = null` reste tirable partout.
     */
    private function epreuveParchemin(Quete $quete, Personnage $personnage): array
    {
        $boites = BestiaireGroupe::duGroupe($quete->groupe)->boites;

        $objet = TirageButin::objetSelonRarete(
            Objet::query()->where('categorie', 'parchemin')->where('rarete', '!=', 'unique')
                ->where(fn ($q) => $q->whereNull('boite')->orWhereIn('boite', $boites)),
            $this->niveauMoyenDuButin($this->herosEngages($quete)),
        );

        if ($objet === null) {
            return ['objet_indisponible' => true];
        }

        return $this->remettreButin(['objet_id' => $objet->id], $personnage, 'objet');
    }

    /**
     * Les HÉROS ENGAGÉS dans la quête. Un compagnon resté au hub ne pèse ni sur le
     * niveau qui incline la rareté du butin, ni sur les maîtrises qui filtrent le
     * vivier (`Equipement::tagsAccessiblesAux()`).
     *
     * @return \Illuminate\Support\Collection<int, Personnage>
     */
    private function herosEngages(Quete $quete): \Illuminate\Support\Collection
    {
        return $quete->etatsPersonnages()->with('personnage')->get()
            ->map(fn ($e) => $e->personnage)->filter();
    }

    /**
     * Le NIVEAU MOYEN des héros engagés, arrondi au plus proche : ce qui incline la
     * rareté du butin (`RareteButin`). UN seul calcul pour le mobilier et l'épreuve
     * du Grimoire — deux copies, jusque-là, dans ce fichier.
     *
     * @param  \Illuminate\Support\Collection<int, Personnage>  $herosEngages
     */
    private function niveauMoyenDuButin(\Illuminate\Support\Collection $herosEngages): int
    {
        return (int) round($herosEngages->map(fn ($p) => (int) $p->niveau)->avg() ?: 1);
    }

    /**
     * Des PV de Body rendus à TOUT LE GROUPE — c'est ce qui distingue une
     * épreuve d'une potion, personnelle par construction.
     *
     * ⚠ Un héros TOMBÉ se relève si le soin le repasse au-dessus de zéro : un
     * soin qui laisserait le compagnon à terre à 3 PV n'aurait aucun sens.
     */
    private function epreuveSoinGroupe(Quete $quete, int $valeur): array
    {
        $valeur = max(0, $valeur);
        $soignes = [];

        foreach ($quete->etatsPersonnages()->with('personnage')->get() as $cible) {
            $heros = $cible->personnage;

            if ($heros === null) {
                continue;
            }

            $avant = (int) $heros->pv_body;
            $heros->update(['pv_body' => min((int) $heros->pv_body_max, $avant + $valeur)]);
            $rendus = (int) $heros->pv_body - $avant;

            if ($cible->tombe && (int) $heros->pv_body > 0) {
                $cible->update(['tombe' => false]);
            }

            if ($rendus > 0) {
                $soignes[] = ['personnage_id' => $heros->id, 'nom' => $heros->nom, 'soin_pv_body' => $rendus];
            }
        }

        return ['soin_groupe' => $soignes];
    }

    /**
     * Libère le héros de ses conditions actives (celles qui ont un compteur).
     *
     * ⚠ La liste vient de `Personnage::conditionsActives()`, le MÊME lecteur que
     * consulte `MoteurEpreuves::offre()` pour décider de proposer l'épreuve : le
     * filtre `duree > 0` n'a pas le droit d'exister en deux exemplaires, ou le
     * menu proposerait ce que l'effet ne dissipe pas.
     */
    private function epreuveRetireCondition(Personnage $personnage): array
    {
        $actives = $personnage->conditionsActives();

        DB::table('personnage_conditions')
            ->where('personnage_id', $personnage->id)
            ->whereIn('condition_id', $actives->pluck('id')->all())
            ->delete();

        return ['retire_condition' => $actives->pluck('nom')->unique()->values()->all()];
    }

    /** Désarme les pièges encore actifs de la salle qui porte l'épreuve. */
    private function epreuveDesarmeSalle(Quete $quete, int $salle): array
    {
        $description = ($quete->carte->grille['salles'] ?? [])[$salle] ?? null;

        if ($description === null) {
            return [];
        }

        return ['desarme_pieges_salle' => $this->pieges->desarmerSalle($quete->carte, $description)];
    }

    /**
     * Met une pièce de mobilier en pièces (2026-08-24).
     *
     * ⚠ Une pièce FOUILLABLE rend UNE dernière fouille à son destructeur, même
     * si tout le groupe l'avait déjà fouillée : c'est le troc — on ouvre le passage
     * et on rafle le fond, mais plus personne ne la fouillera. Le butin passe par
     * `appliquerButin()`, donc l'objet va au fouilleur et l'or à la bourse
     * commune, comme partout ailleurs. CONTENU FINI (2026-11-07) : le fond, c'est
     * ce qui RESTE (`MoteurMobilier::tireesDe()`) ; une pièce VIDE (`estVide()`)
     * n'a plus de fond, et sa destruction ne rend rien.
     *
     * @return array<string, mixed>
     */
    private function fracasserMobilier(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        int $index,
    ): array {
        $entree = ($quete->carte->grille['mobilier'] ?? [])[$index] ?? null;
        $type = $entree === null ? null : Mobilier::find((int) ($entree['mobilier_id'] ?? 0));

        if ($type === null) {
            return [];
        }

        $this->mobilier->detruire($quete->carte, $index, $personnage);

        $payload = ['detruit' => true];

        if (! $type->fouillable || MoteurMobilier::estVide($entree)) {
            return $payload;
        }

        $herosEngages = $this->herosEngages($quete);
        $niveauMoyen = $this->niveauMoyenDuButin($herosEngages);
        $niveauMoyen += $this->talents->valeur($personnage, 'rarete_butin_amelioree');
        $this->annoncerOeilDuPrix($personnage);

        $carte = $this->mobilier->tirerButin(
            $type, $niveauMoyen, $this->equipement->tagsAccessiblesAux($herosEngages),
            BestiaireGroupe::duGroupe($groupe)->boites, MoteurMobilier::tireesDe($entree),
        );
        unset($carte['table_index']);

        // ⚠ Le butin est NICHÉ sous `butin`, jamais fusionné à plat : le payload
        // d'un jet porte déjà `issue` (le résultat du DÉ — réussite, réussite
        // mixte, échec) et `appliquerButin()` porte le sien (le résultat du
        // TIRAGE — tresor, objet, rien). Fusionnés, le second écrasait le
        // premier : le client lisait « objet » là où il attendait « reussite »,
        // et le fil de combat perdait le jet qui venait d'être lancé.
        $payload['fouille_finale'] = true;
        $payload['butin'] = $this->appliquerButin($carte, [], $groupe, $quete, $personnage, $etat, duDeck: false);

        return $payload;
    }

    /**
     * Remet un objet (potion ou artefact) au FOUILLEUR — le premier butin en
     * nature du projet : jusqu'ici seuls l'achat au marché et la restauration de
     * snapshot créaient une ligne d'inventaire.
     *
     * Sac plein : on remet QUAND MÊME, en dépassement, et on lève `sac_deborde`
     * (décision de René). Refuser un artefact unique le perdrait définitivement ;
     * le héros régularise en équipant l'arme, ce qui la sort du sac.
     *
     * @param  array<string, mixed>  $carte
     * @return array<string, mixed>
     */
    private function remettreButin(array $carte, Personnage $personnage, string $issue): array
    {
        $objet = Objet::find((int) ($carte['objet_id'] ?? 0));

        if ($objet === null) {
            // Catalogue incomplet : on ne fabrique pas d'objet fantôme, la
            // fouille est simplement blanche.
            return ['issue' => 'rien', 'objet_indisponible' => true];
        }

        $deborde = ! RangementObjet::peutRanger($personnage, $objet);
        RangementObjet::ranger($objet, $personnage->id);

        $ajout = [
            'objet' => [
                'id' => $objet->id,
                'nom' => $objet->nom,
                'categorie' => $objet->categorie,
                'rarete' => $objet->rarete,
                'emplacement' => $objet->emplacement,
            ],
        ];

        if ($deborde) {
            $ajout['sac_deborde'] = true;
        }

        return $ajout;
    }

    /**
     * DÉFI DU CHEVALIER — déplace l'errant AU CONTACT du Chevalier et le lui
     * fait frapper aussitôt. `null` si aucune case libre à son contact : on ne
     * téléporte pas la bête à trois cases pour qu'elle attaque de loin.
     *
     * Public parce que la réaction se résout dans `MoteurReactions`, qui ne
     * peut pas injecter ce résolveur (cycle par `MoteurDegats`).
     *
     * @return array<string, mixed>|null payload de l'attaque du monstre
     */
    public function releverLeDefi(
        Groupe $groupe,
        Personnage $chevalier,
        EtatPersonnageQuete $etat,
        InstanceMonstre $errant,
    ): ?array {
        $quete = $etat->quete;

        if ($quete === null || $etat->position_x === null) {
            return null;
        }

        $grille = $this->grille($quete, exceptInstanceId: $errant->id);
        $place = null;

        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
            $cx = (int) $etat->position_x + $dx;
            $cy = (int) $etat->position_y + $dy;

            if ($grille->estTraversable($cx, $cy)) {
                $place = ['x' => $cx, 'y' => $cy];
                break;
            }
        }

        if ($place === null) {
            return null;
        }

        $errant->update(['position_x' => $place['x'], 'position_y' => $place['y'], 'revele' => true]);

        $acteur = ['type' => 'monstre', 'id' => $errant->id, 'nom' => $errant->nomAffiche()];

        // « …and IMMEDIATELY attacks you » : le coup part maintenant, pas au
        // tour des monstres. C'est le prix du défi.
        return $this->resoudreAttaqueMonstre(
            $groupe, $errant, $etat, $errant->attaqueEffective(), $acteur, $errant->nomAffiche(),
        );
    }

    /**
     * FRAPPE DU SURGISSEMENT (carte 2024 *Wandering Monster* : « The monster immediately
     * attacks. After they attack, you can continue your turn. »). L'errant frappe `$cible`
     * aussitôt, par le point de passage de l'attaque de monstre (`resoudreAttaqueMonstre()`).
     *
     * Rend `null` s'il ne frappe pas : monstre tombé ou dormant entre-temps, cible à terre,
     * ou cible PAS au contact (le repli « as close as possible » de LR p. 15 : la bête
     * jouera au tour des monstres). Le tour du fouilleur n'est pas clos par la frappe.
     *
     * Public : `MoteurReactions` la donne quand un défi du Chevalier n'est pas relevé
     * (refus, expiration, placement impossible) — `$motif` le dit au fil (`apres_defi`).
     *
     * @param  ?string  $motif  `refuse` | `expire` | `impossible`, ou `null` au surgissement même
     * @return array<string, mixed>|null payload de l'attaque du monstre
     */
    public function frappeDuSurgissement(
        Groupe $groupe,
        InstanceMonstre $errant,
        EtatPersonnageQuete $cible,
        ?string $motif = null,
    ): ?array {
        if ($errant->etat !== 'actif' || ! $errant->revele || $cible->tombe || $cible->position_x === null) {
            return null;
        }

        if (! $this->heroAuContact($errant, (int) $cible->position_x, (int) $cible->position_y, true)) {
            return null;
        }

        $errant->loadMissing('monstre');
        $acteur = ['type' => 'monstre', 'id' => $errant->id, 'nom' => $errant->nomAffiche()];

        return $this->resoudreAttaqueMonstre(
            $groupe, $errant, $cible, $errant->attaqueEffective(), $acteur, $errant->nomAffiche(), apresDefi: $motif,
        );
    }

    /**
     * Le mort-vivant d'un CERCUEIL (`MobilierSeeder`, Tombeau, issue `monstre` ; *Return of the Witch Lord* p. 4-5 :
     * « may contain an undead creature »). Posé sur une case libre ORTHOGONALE au fouilleur — le contact du projet
     * (`Grille::sontAdjacentes()`), le texte du cercueil ne nommant aucune diagonale, là où la carte d'errant dit
     * « adjacent OR DIAGONAL » ; repli sur la case libre la plus proche (`caseLibreProche()`). Actif et révélé :
     * il joue au tour des monstres, SANS frappe de surgissement, que le livret ne prévoit pas pour un cercueil.
     * Le nom vient de la fouille (`MoteurMobilier`). `null` si la créature n'est pas au bestiaire autorisé, ou si
     * rien n'est libre — la fouille ne sort alors rien, et le dit.
     */
    private function spawnDuTombeau(Quete $quete, EtatPersonnageQuete $etat, string $nom): ?InstanceMonstre
    {
        $monstre = Monstre::query()->where('nom_base', $nom)->where('tier', 'base')->first();

        if ($monstre === null || ! BestiaireGroupe::duGroupe($quete->groupe)->autorise($monstre->boites())) {
            return null;
        }

        $place = $this->caseLibreProche($quete, (int) $etat->position_x, (int) $etat->position_y, orthogonal: true);

        if ($place === null) {
            return null;
        }

        return $quete->instancesMonstres()->create([
            'monstre_id' => $monstre->id,
            'pv_body' => $monstre->pv_body,
            'pv_mind' => $monstre->pv_mind,
            'position_x' => $place['x'],
            'position_y' => $place['y'],
            'etat' => 'actif',
            'elite' => false,
            'revele' => true,
        ]);
    }

    /**
     * Instancie un monstre ERRANT (doc 14 §3.2) depuis le bestiaire, placé sur une
     * case libre proche du fouilleur, actif et révélé. S'il a été posé au contact
     * (voisines, diagonales comprises), il frappe aussitôt — `frappeDuSurgissement()`
     * — sauf défi du Chevalier en attente ; sinon il joue au tour des monstres.
     * null si aucune place libre autour du héros.
     *
     * Exception ÉCRITE au contact orthogonal (chantier 2026-10-23) : la carte
     * 2024 dit « on any square adjacent OR DIAGONAL to you », donc la pose et la
     * frappe immédiate gardent les huit cases (`heroAuContact(…, true)`). Ce
     * n'est pas un test de contact à aligner sur `Grille::sontAdjacentes()`.
     *
     * SANS PLAFOND : sa carte revient sous le paquet comme les autres, elle doit
     * donc mordre à chaque fois. QUEL monstre : `MonstreErrant::deLaQuete()`.
     */
    /**
     * @return list<InstanceMonstre> la première au contact, les suivantes « as close as possible » (lot E1) ; vide :
     *                               rien ne sort
     */
    private function spawnErrant(Quete $quete, EtatPersonnageQuete $etat): array
    {
        // AUCUN plafond (décision de René) : la carte « monstre errant » repart
        // sous le paquet comme les autres, donc elle revient — et elle doit
        // mordre à chaque fois. Un budget qui s'épuise transformait la carte la
        // plus fréquente du deck (6 sur 24) en carte blanche.
        //
        // Toujours le MÊME monstre pour une quête donnée — « le monstre errant
        // de la quête » du plateau —, de plus en plus fort au fil de l'arc
        // (René, 2026-11-08) : `MonstreErrant::deLaQuete()`, qui ne prend que
        // dans le bestiaire AUTORISÉ.
        //
        // Mode classique (lot E1) : l'auteur peut en écrire PLUSIEURS, et leur donner un profil (« 2 Skeletons »,
        // l'« Arcane Mummy » et ses sorts) — `MonstreErrant::poseDeLaQuete()`. Une quête générée en sort une, nue.
        $errant = app(MonstreErrant::class)->poseDeLaQuete($quete);

        if ($errant === null) {
            return [];
        }

        $monstre = $errant['monstre'];
        $pose = $errant['pose'];
        $habillage = $quete->estConstruite()
            ? InstanceMonstre::habillageDeQuete($pose, app(\App\Partie\Classique\CatalogueConstructeur::class))
            : null;
        $pvBody = isset($pose['pv_body']) ? (int) $pose['pv_body'] : (int) $monstre->pv_body;
        $pvMind = isset($pose['pv_mind']) ? (int) $pose['pv_mind'] : (int) $monstre->pv_mind;

        $sorties = [];
        for ($n = 0; $n < $errant['nombre']; $n++) {
            // Chaque pose voit les précédentes : `caseLibreProche()` lit les figures déjà en place.
            $place = $this->caseLibreProche($quete, (int) $etat->position_x, (int) $etat->position_y);

            if ($place === null) {
                break;
            }

            $instance = $quete->instancesMonstres()->create([
                'monstre_id' => $monstre->id,
                'pv_body' => $pvBody,
                'pv_mind' => $pvMind,
                'position_x' => $place['x'],
                'position_y' => $place['y'],
                'etat' => 'actif',
                'elite' => false,
                'revele' => true, // errant : surgit et attaque
                // Le PV max et le profil ne s'écrivent qu'en mode classique : un errant généré reste ce qu'il était.
                ...($quete->estConstruite() ? ['pv_body_max' => $pvBody, 'habillage' => $habillage] : []),
            ]);

            // Ses sorts (profil d'auteur ou fiche) armés comme ceux d'une figure posée au départ — mode classique
            // seulement : un errant généré garde le comportement d'avant.
            if ($quete->estConstruite()) {
                $this->dread->reinitialiserUsagesInstance($instance->setRelation('monstre', $monstre), $quete);
            }

            $sorties[] = $instance->refresh();
        }

        return $sorties;
    }

    /**
     * Case libre où poser un errant près de (x, y) — le fouilleur (2026-10-16).
     *
     * 1. Les HUIT voisines, orthogonales ET diagonales : la carte 2024 pose la bête
     *    « on any square adjacent OR DIAGONAL to you ». Avant, l'ordre Manhattan
     *    tentait (x−2, y) avant les diagonales : une bête pouvait naître hors contact.
     * 2. Repli, quand toutes les voisines sont occupées : l'anneau Manhattan croissant
     *    (rayon 2 puis 3), « as close to the searcher as possible » (LR p. 15). Dans ce
     *    cas la bête n'est PAS au contact : `frappeDuSurgissement()` ne la fait pas
     *    frapper, elle joue au tour des monstres.
     *
     * null si rien de libre dans le rayon 3.
     *
     * `$orthogonal` (le mort-vivant d'un TOMBEAU, `spawnDuTombeau()`) : seules les QUATRE voisines
     * orthogonales en première passe — le contact du projet (`Grille::sontAdjacentes()`), le texte du
     * cercueil ne nommant aucune diagonale. Le repli Manhattan reste le même.
     *
     * @return array{x: int, y: int}|null
     */
    /**
     * NOTES DE QUÊTE, déclencheur « entrée » (mode classique) : signale chaque case que le héros vient de fouler, et
     * la salle où il vient d'ENTRER (la case d'avant n'en était pas). Le trajet d'une marche est celui que le
     * résultat publie (`chemin`) ; toute autre action qui déplace (un saut, un sort) ne compte que sa case d'arrivée.
     *
     * @param  array{x: int, y: int}|null  $avant  la case du héros AVANT l'action
     * @param  array<string, mixed>  $resultat
     */
    /**
     * Lot E1 : tous les héros DEBOUT et sur le plateau sont-ils dans cette salle ? Celui qui vient d'y entrer y est (sa case
     * d'arrivée, déjà écrite) ; un héros encore dehors, devant la porte d'entrée, ne l'est pas.
     */
    private function tousLesHerosDansLaSalle(Quete $quete, int $salle, int $entrantId): bool
    {
        foreach ($quete->etatsPersonnages()->get() as $e) {
            if ($e->tombe || $e->personnage_id === $entrantId) {
                continue;
            }
            if ($e->position_x === null || $this->salleA($quete, (int) $e->position_x, (int) $e->position_y) !== $salle) {
                return false;
            }
        }

        return true;
    }

    /**
     * Une marche que le héros ne choisit pas (chemin imposé, lot E2 — `Classique\CheminImpose`) : la salle découverte, les
     * notes des cases foulées (si `$notes`), le brouillard des couloirs — les mêmes crochets qu'une marche choisie.
     * `$avant` à `null` : le héros attendait hors du plateau.
     *
     * @param  list<array{x: int, y: int}>  $chemin
     */
    public function apresMarcheImposee(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, ?array $avant, array $chemin, bool $notes = true): void
    {
        $this->decouvrirSalle($groupe, $quete, $etat, $personnage);
        $arrivee = end($chemin);
        if ($arrivee !== false) {
            $this->revelerSalleEn($quete, (int) $arrivee['x'], (int) $arrivee['y'], $personnage);
        }
        if ($notes) {
            $this->signalerEntrees($quete, $personnage, $avant ?? ['x' => -1, 'y' => -1], $etat->fresh(), ['type' => 'deplacement', 'chemin' => $chemin]);
        } else {
            app(\App\Partie\Classique\SalleSansMagie::class)->actualiser($quete->fresh(), $personnage);
        }
        app(\App\Partie\Classique\CouloirsVus::class)->mettreAJour($quete->fresh());
    }

    private function signalerEntrees(Quete $quete, Personnage $personnage, ?array $avant, ?EtatPersonnageQuete $etat, array $resultat): void
    {
        if (! $quete->estConstruite() || $avant === null || $etat === null || $etat->position_x === null) {
            return;
        }

        $arrivee = ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];
        $trajet = ($resultat['type'] ?? null) === 'deplacement' && is_array($resultat['chemin'] ?? null) && $resultat['chemin'] !== []
            ? array_map(fn (array $c) => ['x' => (int) $c['x'], 'y' => (int) $c['y']], $resultat['chemin'])
            : ($arrivee === $avant ? [] : [$arrivee]);

        $notes = app(NotesDeQuete::class);
        $precedente = $avant;
        $tablePortes = data_get($quete->documentConstruit(), 'regles.portes_teleportation');
        $bordsDePorte = [];
        if (is_array($tablePortes) && $quete->carte !== null) {
            foreach ((array) ($quete->carte->grille['portes'] ?? []) as $p) {
                $dx = ($p['cote'] ?? 'e') === 'e' ? 1 : (($p['cote'] ?? '') === 'o' ? -1 : 0);
                $dy = ($p['cote'] ?? '') === 's' ? 1 : (($p['cote'] ?? '') === 'n' ? -1 : 0);
                $bordsDePorte[Grille::cleArete((int) $p['x'], (int) $p['y'], (int) $p['x'] + $dx, (int) $p['y'] + $dy)] = true;
            }
        }

        $portails = app(\App\Partie\Classique\Portails::class);
        foreach (array_values($trajet) as $rangCase => $case) {
            if ($case !== $precedente) {
                if ($quete->tousLesHerosOntFranchi($precedente['x'], $precedente['y'])) {
                    $notes->signaler($quete, MotsClesQuete::DERNIER_HEROS_PASSE, ['case' => $precedente], $personnage);
                }

                // PORTAILS (mode classique, lot E2 — *First Light* q. 2) : franchir l'arête d'un portail arrête la marche sur la
                // case d'avant ; les cases au-delà sont rendues, et le héros choisit son numéro (menu forcé, `Classique\Portails`).
                if (($portail = \App\Partie\Classique\Portails::entre($quete, $precedente, $case)) !== null
                    && \App\Partie\Classique\Portails::enAttente($quete, $personnage) === null) {
                    $portails->interrompre($quete, $personnage, $etat, $portail, $precedente, count($trajet) - $rangCase);
                    break;
                }

                // ENTRÉE PAR UNE PORTE SECRÈTE (mode classique, lot E2 — *First Light* q. 9 : « The first time a hero enters a room
                // via a secret door, they roll one additional Attack die that turn ») : `Classique\EntreeParPorteSecrete`.
                app(\App\Partie\Classique\EntreeParPorteSecrete::class)->franchir($quete, $personnage, $etat, $precedente, $case);

                // PORTES À TÉLÉPORTATION `2d6` (mode classique, lot K5n, *Castle of Mystery* q. 10) : franchir une porte
                // interrompt la marche, lance 2d6 et téléporte sur la case correspondante (1 dégât de collision si occupée).
                if ($bordsDePorte !== [] && isset($bordsDePorte[Grille::cleArete($precedente['x'], $precedente['y'], $case['x'], $case['y'])])) {
                    if ($this->teleporterParPorte($quete, $personnage, $etat) !== null) {
                        break;
                    }
                }

                $salle = $this->salleA($quete, $case['x'], $case['y']);
                $entre = $salle !== null && $salle !== $this->salleA($quete, $precedente['x'], $precedente['y']);

                $notes->signaler($quete, MotsClesQuete::ENTREE, ['case' => $case, 'salle' => $entre ? $salle : null], $personnage);

                // DÉGUISÉ AU CONTACT (lot E2, F6646 q. 2 B, C) : la figure endormie qui le permet est retirée, sans action.
                app(\App\Partie\Classique\Deguisement::class)->retirerAuContact($quete, $etat, $personnage, (int) $case['x'], (int) $case['y']);

                // ARRÊT (lot E2) : une note de cette case a arrêté la marche (piège à errant) — le héros reste ici.
                if ($notes->consommerArret()) {
                    $etat->update(['position_x' => (int) $case['x'], 'position_y' => (int) $case['y']]);
                    break;
                }

                // REBORD DE CREVASSE (lot E2 — F5815 q. 4 E) : la première case de la salle, un dé ; glissé, la marche s'arrête.
                if ($entre && ($crevasse = app(\App\Partie\Classique\Crevasse::class)->entrer($quete->groupe, $quete, $personnage, $etat, $case, $precedente)) !== null
                    && $crevasse['arret']) {
                    break;
                }


                // Lot E1 : la salle QUITTÉE (« each time a room is exited »), et TOUS les héros debout entrés.
                $salleQuittee = $this->salleA($quete, $precedente['x'], $precedente['y']);
                if ($salleQuittee !== null && $salleQuittee !== $salle) {
                    $notes->signaler($quete, MotsClesQuete::SALLE_QUITTEE, ['salle' => $salleQuittee], $personnage);
                }
                if ($entre && $this->tousLesHerosDansLaSalle($quete, $salle, (int) $personnage->id)) {
                    $notes->signaler($quete, MotsClesQuete::TOUS_ENTRES, ['salle' => $salle], $personnage);
                }
                $quete->noterPassageSurCase($case['x'], $case['y'], (int) $personnage->id);

                if ($case !== $arrivee && $quete->tousLesHerosOntFranchi($case['x'], $case['y'])) {
                    $notes->signaler($quete, MotsClesQuete::DERNIER_HEROS_PASSE, ['case' => $case], $personnage);
                }

                // TÉLÉPORTÉ par la note (lot K5f) : il n'a pas foulé la suite du trajet — elle ne déclenche plus rien.
                $ici = $etat->fresh();
                if ($ici !== null && ((int) $ici->position_x !== $arrivee['x'] || (int) $ici->position_y !== $arrivee['y'])) {
                    break;
                }
            }

            $precedente = $case;
        }

        // Lot E2 (G0052 q. 3) : la QUÊTE À ÉTAGES — le héros remonté sur l'escalier, l'étage vidé, tous là : l'étage suivant.
        if ($trajet !== []) {
            app(\App\Partie\Classique\Etages::class)->apresMarche($quete->groupe, $quete->fresh(), $avant, $arrivee);
        }
        // Lot E2 (G0052 q. 10 G) : « When every hero stands at a different doorway » — après chaque pas, la porte de chaque héros.
        if ($trajet !== []) {
            $notes->signaler($quete, MotsClesQuete::TOUS_AUX_PORTES, ['portes' => $this->portesDesHeros($quete)], $personnage);
        }
        // SALLE SANS MAGIE (lot E2, G0052 q. 10 G) : les dés suivent la salle, la magie se dissipe en y entrant.
        app(\App\Partie\Classique\SalleSansMagie::class)->actualiser($quete->fresh(), $personnage);
    }

    /**
     * La porte où se tient chaque héros debout sur le plateau (index dans `carte.portes`), ou `null` pour un héros qui ne se
     * tient à aucune — sur l'une des deux cases que la porte sépare (`Grille::casesPorte()`).
     *
     * @return list<int|null>
     */
    public function portesDesHeros(Quete $quete): array
    {
        $portes = (array) ($quete->carte?->grille['portes'] ?? []);

        return $quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->get()
            ->map(function (EtatPersonnageQuete $e) use ($portes) {
                $ici = ['x' => (int) $e->position_x, 'y' => (int) $e->position_y];
                foreach ($portes as $i => $porte) {
                    if (in_array($ici, Grille::casesPorte($porte), true)) {
                        return (int) $i;
                    }
                }

                return null;
            })->values()->all();
    }

    private function caseLibreProche(Quete $quete, int $x, int $y, bool $orthogonal = false): ?array
    {
        // Le calcul vit dans `CaseLibre` : les notes de quête du mode classique posent leurs apparitions par lui aussi.
        return CaseLibre::proche($this->grille($quete), $x, $y, $orthogonal);
    }

    /**
     * Logique partagée après qu'un héros a joué (via une condition ou une
     * action normale) : détection fin de quête + déclenchement phase monstres.
     *
     * @param  array<string, mixed>  $resultat
     * @return array<string, mixed>
     */
    /**
     * Le combat est-il terminé ? — plus aucun monstre **ENGAGÉ**, c'est-à-dire
     * ni vaincu ni encore dormant derrière une porte close.
     *
     * ⚠ Ce n'est PAS « plus aucun monstre dans le donjon » (décision de René,
     * 2026-08-06). `etat = actif` signifie seulement « pas encore vaincu » :
     * une quête garde des monstres actifs mais `revele = 0` dans les salles
     * jamais ouvertes. Les confondre repoussait la fin du combat au nettoyage
     * COMPLET du donjon — un buff « un combat » couvrait alors toute la
     * descente. On termine bien le combat en cours quand la salle est nettoyée,
     * même s'il reste des ennemis endormis ailleurs ; rouvrir une porte plus
     * loin rouvre un NOUVEAU combat.
     */
    private function combatTermine(Quete $quete): bool
    {
        return ! $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true)
            ->exists();
    }

    /**
     * Expire les buffs `fin_du_combat` (Potion de rage, Peau de Pierre) dès que
     * plus aucun monstre n'est engagé. Idempotent : appelable après chaque
     * action sans risque.
     *
     * ⚠ Porte aussi deux nettoyages « The Frozen Horror » (doc 18 §2), pour la
     * même raison qu'elle porte déjà l'expiration des buffs : c'est le point
     * de passage appelé après CHAQUE action de héros, quel que soit le chemin
     * qui a tué un monstre (frappe, sort, eau bénite…) — la libération de
     * l'étreinte du Yéti et la restitution du butin du Gremlin doivent suivre
     * la mort sans délai, pas attendre le prochain tour de la victime.
     */
    private function verifierFinDuCombat(Quete $quete): void
    {
        $this->dread->libererEtreintesOrphelines($quete);
        $this->dread->restituerButinsRecuperes($quete);

        if ($this->combatTermine($quete)) {
            $this->sorts->expirerBuffsQuete($quete, DureeEffet::FIN_DU_COMBAT);
        }
    }

    /**
     * Plus aucun monstre actif du tout : le donjon est nettoyé (victoire).
     *
     * Passe par un helper car trois chemins y mènent (déplacement, action,
     * phase des alliés) : les laisser diverger, c'est garantir qu'un buff
     * survive par l'un d'eux. Un donjon nettoyé implique un combat terminé,
     * d'où la délégation — une seule définition de la fin du combat.
     *
     * @param  array<string, mixed>  $resultat
     * @return array<string, mixed>
     */
    private function donjonNettoye(array $resultat, Quete $quete): array
    {
        // TOURNOI DU MODE CLASSIQUE (lots TC3-TC4) : le Defender éteint, la vague suivante entre (« continue the battle
        // round with the new combatants ») ; sans vague, le tournoi est gagné — la quête se termine, sans sortie à chercher.
        $groupeTournoi = $quete->groupe;
        if ($groupeTournoi !== null && $groupeTournoi->estClassique() && $quete->estTournoi() && $quete->fresh()?->etat === 'en_cours') {
            $vague = app(\App\Partie\Classique\TournoiClassique::class)->vagueSuivante($groupeTournoi, $quete);
            if ($vague !== null) {
                $resultat['vague_tournoi'] = $vague;

                return $resultat;
            }
            $resultat['donjon_nettoye'] = true;
            $this->verifierFinDuCombat($quete);
            $resultat['tournoi_gagne'] = true;
            $resultat['quete'] = $this->terminerQuete($groupeTournoi, $quete);

            return $resultat;
        }

        $resultat['donjon_nettoye'] = true;
        $this->verifierFinDuCombat($quete);

        // ARÈNE (lot T2) : « the battle ends when one team has been completely defeated » (livret F9528 p. 12). Le
        // Defender éteint, le Challenger a gagné : pas de fouille ni de vote de sortie, le combat est clos.
        $groupe = $quete->groupe;
        if ($groupe !== null && $groupe->estArene() && $quete->fresh()?->etat === 'en_cours') {
            $quete->update(['etat' => 'terminee']);
            // Palmarès (lot A6) : écrit AVANT le retour au hub, tant que les doublures sont encore au combat.
            app(\App\Partie\Arene\PalmaresArene::class)->enregistrer($groupe, $quete, victoire: true);
            $groupe->update(['phase' => 'hub', 'quete_courante_id' => null]);
            Journal::ajouter($groupe, 'systeme', ['action' => 'arene_victoire', 'quete_id' => $quete->id]);
            $resultat['arene_victoire'] = true;
        }

        return $resultat;
    }

    /** MODE STANDARD (lot K6) : les morts de `MortHeroic::mortsStandard()`, annoncées au fil. Rien hors Standard. */
    private function annoncerMortsStandard(Groupe $groupe, Quete $quete): void
    {
        foreach (app(\App\Partie\Classique\MortHeroic::class)->mortsStandard($groupe, $quete) as $annonce) {
            app(TamponAnnonces::class)->annoncer($groupe, $annonce);
        }
    }

    private function apresActionHeros(array $resultat, Groupe $groupe, Quete $quete): array
    {
        // MODE STANDARD (lot K6) : le héros tombé pendant cette action (piège, tir ami) meurt maintenant, avant qu'un
        // compagnon puisse le soigner — « you can't be saved by a fellow hero's spell or potion ».
        $this->annoncerMortsStandard($groupe, $quete);

        // Hook post-combat (portes « monstres_vaincus ») aussi sur les chemins
        // à retour anticipé (héros endormi/commandé).
        $this->revelerDerriere($groupe, $quete, $this->portes->ouvrirParMonstresVaincus($groupe, $quete));

        // Fin du COMBAT (plus aucun monstre engagé), avant la fin de QUÊTE :
        // les dormants derrière les portes closes ne prolongent pas un combat.
        $this->verifierFinDuCombat($quete);
        $this->echouerSiCaptifCacheTombe($groupe, $quete);

        // ⚠ Le donjon nettoyé ne court-circuite PLUS la fin de round.
        //
        // Il le faisait, et c'était un gel silencieux : le dernier héros à
        // terminer son tour après la mort du dernier monstre repartait par ici
        // sans que le round ne se rouvre. Tout le monde restait `a_joue = true`,
        // `GenererMenu` ne produit rien pour un héros qui a joué, et
        // `quitter_donjon` n'est offert que tant qu'il ne l'a pas fait : plus un
        // seul menu, aucune erreur, et rien à faire depuis un téléphone. Trouvé
        // en partie réelle le 2026-08-15.
        //
        // Le drapeau se pose donc à la FIN, une fois le round régulièrement
        // bouclé — un donjon vide se joue encore : on fouille, on ouvre les
        // portes qui restent, et c'est un vote qui clôt la quête.
        //
        // ⚠ Même garde ALLIÉE que dans `resoudre()` (chantier 3a) :
        // `acteurActif()`, pas seulement les héros.
        if ($groupe->estEnTournoi()) {
            // ARÈNE (lot T2) : ces chemins ont tous clos l'activation du héros (endormi, commandé) — le Defender répond.
            $resultat = $this->relaisArene($resultat, $groupe, $quete);
        } elseif (app(OrdreDuTour::class)->acteurActif($groupe) === null) {
            $resultat = $this->jouerFinDeRound($resultat, $groupe, $quete);
            $this->verifierFinDuCombat($quete); // les alliés ont pu achever le dernier
        }

        if (! $quete->instancesMonstres()->where('etat', 'actif')->exists()) {
            return $this->donjonNettoye($resultat, $quete);
        }

        return $resultat;
    }

    /**
     * MODE ARÈNE, lot T2 — le RELAIS de l'activation alternée (livret F9528 p. 12) : un héros vient de finir son
     * activation, le Defender active UNE figure qui n'a pas joué ce round. Quand le Challenger n'a plus personne à
     * activer, le Defender enchaîne toutes les siennes et le round se referme ; quand c'est le Defender qui est à court,
     * le Challenger enchaîne (rien à faire ici : ses héros ont toujours la main, `OrdreDuTour::acteurPour()`).
     *
     * `$apresUneManoeuvre` : la manœuvre du héros vient de se refermer (`resoudre()`) — ce n'était pas une activation, et
     * le Defender seul ne répond pas à une manœuvre par sa propre manœuvre.
     *
     * @param  array<string, mixed>  $resultat
     * @return array<string, mixed>
     */
    private function relaisArene(array $resultat, Groupe $groupe, Quete $quete, bool $apresUneManoeuvre = false): array
    {
        if (! $quete->instancesMonstres()->where('etat', 'actif')->exists()) {
            return $resultat; // le Defender est éteint : `donjonNettoye()` déclare la victoire
        }

        $manoeuvres = app(\App\Partie\Arene\ManoeuvreSolo::class);
        $avant = [];
        $monstresRestants = $this->monstresAActiverEnArene($quete) > 0;

        // COMBATTANT SEUL (lot T5, F9528 p. 16) : la dernière figure du Defender a déjà joué son activation du round —
        // elle prend une manœuvre de base après celle du héros. Avant que le round ne se referme, le cas échéant.
        if (! $apresUneManoeuvre && ! $monstresRestants && ($solo = $manoeuvres->defenderSolo($quete)) !== null) {
            $manoeuvre = $this->manoeuvreDuDefender($groupe, $quete, $solo);

            if ($manoeuvre !== null) {
                $avant[] = $manoeuvre;
                $this->verifierFinDuCombat($quete);
            }
        }

        // Relu APRÈS la manœuvre : elle a pu faire tomber le dernier héros qui avait encore la main.
        $herosRestants = app(OrdreDuTour::class)->acteurActif($groupe->fresh()) !== null;

        if ($monstresRestants || ! $herosRestants) {
            $resultat['tour_monstres'] = $this->phaseMonstres($groupe, $quete, 0, $herosRestants ? 1 : null);
            $this->verifierFinDuCombat($quete);
        }

        // La manœuvre se lit dans le même fil que les activations du Defender, avant elles.
        if ($avant !== []) {
            $resultat['tour_monstres'] = [...($resultat['tour_monstres'] ?? []),
                'actions' => [...$avant, ...($resultat['tour_monstres']['actions'] ?? [])]];
        }

        return $resultat;
    }

    /**
     * MODE ARÈNE, lot T2 — le Defender ouvre le combat (« the Defender team starts the first round », p. 16) : UNE
     * figure s'active avant que le Challenger ne joue. Appelé par `DemarreurArene`. Depuis le 2026-11-12, c'est
     * {@see self::ouvrirPremierRound()} qui fait l'ouverture : les effets de début de tour des doublures d'abord, puis
     * cette activation — l'ordre que `ouvrirNouveauTour()` tient déjà à chaque round suivant.
     *
     * @return array<string, mixed>
     */
    public function ouvrirCombatArene(Groupe $groupe, Quete $quete): array
    {
        if (! $groupe->estArene()) {
            throw \App\Partie\Arene\RefusArene::pasUnGroupeDArene($groupe);
        }

        return $this->ouvrirPremierRound($groupe, $quete);
    }

    /**
     * OUVERTURE DU ROUND 1 — en campagne (`DemarreurQuete`) comme en arène (`ouvrirCombatArene()`), 2026-11-12, René :
     * « applique en campagne et en arène ».
     *
     * Le premier round s'ouvrait sans rien : le démarreur posait les héros, et ils avaient la main. Or un effet posé AVANT
     * le départ — une malédiction du loup-garou (durable d'une quête à l'autre), un Étourdi, un gel resté d'une quête close
     * — n'était lu qu'à l'ouverture d'un round SUIVANT : il ne prenait donc jamais effet au premier round de la quête.
     *
     * Le round 1 passe par le MÊME point de passage que les rounds suivants, `ouvrirTourDesHeros()`, et dans le MÊME ordre :
     *   - en campagne, les effets des héros sont lus à l'ouverture ; si plus aucun héros ne peut agir, Zargon joue un tour
     *     de plus (`phase_rejouee`), exactement comme `phaseMonstres()` après `ouvrirNouveauTour()` ;
     *   - en arène, les effets des doublures passent AVANT l'activation d'ouverture du Defender : c'est ce que
     *     `ouvrirNouveauTour()` fait au round suivant (le journal le montre : jet, marqueur `nouveau_tour`, puis la première
     *     figure). Le contrat disait « juste après » ; le code, et donc le journal, disent avant — c'est le code qui fait foi.
     *
     * Ce qui s'y passe est journalisé (`ouvrirTourDesHeros()`, `rejouerPhaseMonstres()`) ET publié sur le fil et la table
     * ({@see self::annoncerOuverture()}) : un effet automatique que rien n'annonce est injouable. Un effet ne passe qu'une
     * fois par round — cette méthode n'est appelée qu'au démarrage, et les rounds suivants restent à `ouvrirNouveauTour()`.
     *
     * ⚠ À appeler APRÈS que la quête est en cours (phase, `quete_courante_id`) et AVANT le snapshot `debut_quete` : une
     * reprise doit ramener l'état tel que les joueurs l'ont vu, jet déjà fait.
     *
     * Défaut trouvé par la validation par combats d'agents (arène, 2026-11-12) : le premier round ne lisait aucun effet de
     * début de tour, et le loup-garou durable ne faisait pas son jet à la première manche de chaque quête.
     *
     * @return array<string, mixed>  `tour_monstres.actions`, comme le résultat d'un round
     */
    public function ouvrirPremierRound(Groupe $groupe, Quete $quete): array
    {
        $ouvertures = $this->ouvrirTourDesHeros($groupe, $quete);

        if ($this->personneNePeutJouer($groupe, $quete)) {
            $phase = $this->rejouerPhaseMonstres($groupe, $quete, $ouvertures, 0);
        } elseif ($groupe->estEnTournoi()) {
            $phase = $this->phaseMonstres($groupe, $quete, 0, 1);
            $phase['actions'] = [...$ouvertures, ...$phase['actions']];
        } else {
            $phase = ['actions' => $ouvertures];
        }

        $this->verifierFinDuCombat($quete);

        $resultat = ['tour_monstres' => $phase];
        $this->annoncerOuverture($groupe, $quete, $resultat);

        return $resultat;
    }

    /**
     * Le fil et la table pour l'ouverture d'un round : le MÊME montage qu'un choix (`ExecutionChoix::executer()`) — le
     * journal de combat (`JournalCombatDiffuse`), puis une scène par action (`SceneTable`), sous la séquence du journal.
     * Publié depuis le RÉSULTAT, jamais depuis les événements journalisés à côté (règle de `TamponAnnonces`). Rien à dire,
     * rien de diffusé.
     *
     * L'acteur d'une scène est le premier héros de la quête (ordre d'initiative) : il ne sert qu'aux actions de héros, et
     * une ouverture ne porte que des effets de début de tour et des gestes de figures.
     *
     * @param  array<string, mixed>  $resultat
     */
    private function annoncerOuverture(Groupe $groupe, Quete $quete, array $resultat): void
    {
        $sequence = (int) Evenement::query()->where('groupe_id', $groupe->id)->max('sequence');

        $lignes = app(JournalCombat::class)->depuisResultat($resultat, 'Le maître du jeu');

        if ($lignes !== []) {
            broadcast(new JournalCombatDiffuse($groupe, $lignes, $sequence));
        }

        $acteur = $quete->etatsPersonnages()->with('personnage')->orderBy('id')->first()?->personnage;

        if ($acteur !== null) {
            foreach (app(SceneDeTable::class)->depuisResultat($resultat, $acteur, $this->figuresEnMarche()) as $scene) {
                broadcast(new SceneTableEvent($groupe, $scene, $sequence));
            }
        }

        // Puis ce qui est né PENDANT l'ouverture (une chute au passage d'un monstre) : même ordre qu'un choix.
        app(TamponScenes::class)->vider($this->figuresEnMarche());
    }

    /**
     * TROPHÉE (lot T4) : le héros boit une potion de la réserve du Challenger — +2 PV, jusqu'à son maximum.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreTropheePotion(Groupe $groupe, Quete $quete, Personnage $personnage, array $option, array $acteur): array
    {
        $trophees = app(\App\Partie\Arene\TropheesArene::class);
        $max = (int) $personnage->pv_body_max;

        if ((int) $personnage->pv_body >= $max) {
            throw ValidationException::withMessages(['option_id' => 'Vous n\'êtes pas blessé.']);
        }

        if (! $trophees->defausser($quete, \App\Partie\Arene\TropheesArene::CHALLENGER, \App\Partie\Arene\TropheesArene::POTION)) {
            throw ValidationException::withMessages(['option_id' => 'Plus de potion dans la réserve du Challenger.']);
        }

        $avant = (int) $personnage->pv_body;
        $personnage->update(['pv_body' => min($max, $avant + \App\Partie\Arene\TropheesArene::SOIN_POTION)]);

        $payload = [
            'type' => 'trophee_potion', 'option_id' => $option['id'], 'camp' => \App\Partie\Arene\TropheesArene::CHALLENGER,
            'nom' => $personnage->nom, 'soin' => (int) $personnage->pv_body - $avant,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * TROPHÉE (lot T4) — l'ÉLAN : « At any time, a combatant may discard any trophy tile to add 2 squares to their
     * movement » (F9528 p. 13). La tuile choisie (liste blanche du menu) quitte la réserve, et la réserve de cases du
     * tour gagne 2 — ouverte au besoin, exactement comme au premier pas (`pointsDeplacement()`).
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreTropheeElan(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $parametres, array $acteur): array
    {
        $entree = $this->entreeChoisie($option, $parametres, 'tuiles');

        if ($etat->deplacement_tour === null || $etat->a_deplace) {
            throw ValidationException::withMessages(['option_id' => 'Le déplacement de ce tour est déjà terminé.']);
        }

        if (! app(\App\Partie\Arene\TropheesArene::class)->defausser($quete, \App\Partie\Arene\TropheesArene::CHALLENGER, (string) $entree['cle'])) {
            throw ValidationException::withMessages(['parametres' => 'Cette tuile n\'est plus dans la réserve du Challenger.']);
        }

        $restant = $this->pointsDeplacement($personnage, $etat, (int) $etat->deplacement_tour)['restant'];
        $etat->update(['deplacement_restant' => $restant + \App\Partie\Arene\TropheesArene::CASES_ELAN]);

        $payload = [
            'type' => 'trophee_elan', 'option_id' => $option['id'], 'nom' => $personnage->nom,
            'tuile' => (string) ($entree['nom'] ?? $entree['cle']), 'cases' => \App\Partie\Arene\TropheesArene::CASES_ELAN,
            'deplacement_restant' => $restant + \App\Partie\Arene\TropheesArene::CASES_ELAN,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * ARÈNE, lot T5 — la MANŒUVRE DE BASE de la figure SEULE du Defender (F9528 p. 16) : « either moving up to their
     * movement speed or rolling 2 Attack dice against an adjacent creature (if they can usually attack diagonally, they
     * may do so in the basic maneuver as well) ». Au contact d'un héros : la frappe à 2 dés. Sinon : la marche vers le
     * plus proche, sans frappe. Une figure qui ne pourrait pas agir (endormie, paralysée…) ne manœuvre pas.
     *
     * @return array<string, mixed>|null  le résultat, ou `null` quand la figure ne manœuvre pas
     */
    private function manoeuvreDuDefender(Groupe $groupe, Quete $quete, InstanceMonstre $instance): ?array
    {
        if (! app(\App\Partie\Arene\ManoeuvreSolo::class)->defenderPeutManoeuvrer($instance) || ! $instance->revele) {
            return null;
        }

        $cibles = $this->ciblesDesMonstres($quete);

        if ($cibles->isEmpty()) {
            return null;
        }

        $nomMonstre = $instance->nomAffiche();
        $acteur = ['type' => 'monstre', 'id' => $instance->id, 'nom' => $nomMonstre];
        $annonce = ['type' => 'manoeuvre_solo', 'camp' => \App\Partie\Arene\TropheesArene::DEFENDER, 'nom' => $nomMonstre, 'geste' => 'defender'];

        $grille = $this->grille($quete, exceptInstanceId: $instance->id, franchitAllies: true);
        $this->appliquerModeDeMarche($grille, $instance);
        $meilleure = $this->cibleLaPlusProche($quete, $instance, $cibles, $grille, $this->dread->aCapacite($instance, 'attaque_diagonale'));

        if ($meilleure === null) {
            return null;
        }

        [$cible, $chemin] = $meilleure;

        if ($chemin === []) {
            if (! $cible instanceof EtatPersonnageQuete) {
                return null;
            }

            Journal::ajouter($groupe, 'action', $annonce, $acteur);
            $frappe = $this->resoudreAttaqueMonstre($groupe, $instance, $cible, \App\Partie\Arene\ManoeuvreSolo::DES_ATTAQUE, $acteur, $nomMonstre);

            return $this->actionsEnchainees($annonce, $frappe);
        }

        if ($instance->monstre->estImmobile() || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENCHAINE)) {
            return null;
        }

        Journal::ajouter($groupe, 'action', $annonce, $acteur);
        $marche = $this->marcheVersLaCible($groupe, $quete, $instance, $grille, $chemin, $nomMonstre, $acteur);

        if ($marche['chemin'] === []) {
            return $annonce;
        }

        // La marche faite se journalise et se publie, brûlure comprise (contrat « Une activation de monstre publie TOUT »,
        // 2026-11-12) : elle ne disparaissait plus du fil quand une brûlure la suivait.
        Journal::ajouter($groupe, 'action', $marche['deplacement'], $acteur);

        if ($marche['brulure'] !== null) {
            return $this->actionsEnchainees($annonce, $this->enchainerMarche($marche, $marche['brulure']));
        }

        app(\App\Partie\Arene\TropheesArene::class)->ramasserMonstre($groupe, $quete, $instance->fresh()->load('monstre'));

        return $this->actionsEnchainees($annonce, $marche['deplacement']);
    }

    /**
     * MONSTER VS MONSTER (lot A9c) — les cases où un joueur peut ARRÊTER cette figure : atteignables sur la grille du
     * passage dans son déplacement du catalogue, et où la MARCHE s'arrête exactement (`trajetDeLaMarche()`, la règle que
     * `deplacerMonstreArene()` applique). Clé `x,y` → chemin.
     *
     * ⚠ 2026-11-12, validation par combats d'agents : une case n'est offerte QUE si la marche, appliquée à son chemin,
     * s'y arrête. Un Ogre champion (emprise 1×2) se voyait offrir (5,5) — le plus court chemin passe par (7,4), où sa
     * seconde case tombe sur un gravat — et la marche s'arrêtait en (8,4) : l'arrivée seule était testée, pas le pas
     * qui y mène. Une seule règle, lue des DEUX côtés : aucune case publiée n'est plus une promesse.
     *
     * @return array<string, list<array{x: int, y: int}>>
     */
    public function destinationsMonstreArene(Quete $quete, InstanceMonstre $instance): array
    {
        if ($instance->position_x === null || $instance->monstre->estImmobile()
            || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENCHAINE)
            || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_PARALYSE)) {
            return [];
        }

        $grille = $this->grille($quete, exceptInstanceId: $instance->id, franchitAllies: true);
        $this->appliquerModeDeMarche($grille, $instance);
        $reelle = $this->grille($quete, exceptInstanceId: $instance->id);
        $destinations = [];

        foreach ($grille->casesAtteignables((int) $instance->position_x, (int) $instance->position_y, $instance->deplacementEffectif()) as $cle => $chemin) {
            [$x, $y] = array_map(intval(...), explode(',', (string) $cle));

            if ($chemin !== [] && $this->trajetDeLaMarche($quete, $instance, $grille, $reelle, $chemin)['arrivee'] === ['x' => $x, 'y' => $y]) {
                $destinations[$cle] = $chemin;
            }
        }

        return $destinations;
    }

    /**
     * LA MARCHE, UNE SEULE RÈGLE (2026-11-12) : où s'arrête une figure qui suit `$chemin`, et par quelles cases elle passe.
     *
     * Pure : ni déplacement, ni écriture, ni journal. Deux lecteurs, qui ne peuvent donc pas diverger :
     * `marcheVersLaCible()`, qui applique le résultat, et `destinationsMonstreArene()`, qui n'offre que les cases où ce
     * trajet s'arrête EXACTEMENT. Une grande figure avance tant que son EMPRISE tient sur le passage (`empriseLibre()`),
     * et ne s'arrête que là où `empriseOuSArreter()` le permet, sur la grille réelle ; une figure d'une case recule
     * jusqu'à la dernière case où elle peut s'arrêter (`derniereCaseOuSArreter()`). Les chausse-trappes tronquent le
     * chemin d'abord, comme avant.
     *
     * @param  list<array{x: int, y: int}>  $chemin  le chemin vers la cible, sans la case de départ
     * @param  Grille  $grille  le PASSAGE (les autres figures s'y franchissent)
     * @param  Grille  $reelle  la grille NORMALE (ce qui est réellement occupé)
     * @return array{chemin: list<array{x: int, y: int}>, arrivee: array{x: int, y: int}|null}  le parcours réel, et sa fin
     */
    private function trajetDeLaMarche(Quete $quete, InstanceMonstre $instance, Grille $grille, Grille $reelle, array $chemin, bool $enMarche = false): array
    {
        $aucun = ['chemin' => [], 'arrivee' => null];

        if ($chemin === []) {
            return $aucun;
        }

        // CHAUSSE-TRAPPES : la carte dit « a creature », donc les monstres aussi — c'est même contre eux qu'on les sème.
        // ⚠ On tronque AVANT `derniereCaseOuSArreter()`, jamais après : cette méthode garantit que la case finale est
        // légale, et raccourcir son résultat déposerait la créature n'importe où. Le chemin du BFS part de la case
        // SUIVANTE : on lui repique la position de la figure en tête, puis on la retire.
        // ⚠ Sauf l'ÉTHÉRÉ : « Ethereal monsters are unaffected by all traps, including caltrops placed by heroes » (Dread
        // Moon p. 6, répété p. 36) — `docs/plan-correctifs-2026-10-04.md` C1.
        if (! $this->dread->aCapacite($instance, 'ethere')) {
            $departMonstre = ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y];
            $tronque = $this->tronquerSurChausseTrappes($quete, [$departMonstre, ...$chemin], null, $instance, $enMarche);
            $chemin = array_slice($tronque, 1);
        }

        // ⚠ POINTS de déplacement, pas nombre de cases (doc 18 §4, Rivière Gelée) : `pasAffordables()` compte les points
        // réellement dépensés et rend l'INDEX que `derniereCaseOuSArreter()` attend.
        $pas = $grille->pasAffordables($chemin, $instance->deplacementEffectif());

        if ($instance->monstre->grandeTaille()) {
            // Déplacement multi-cases (3.9) — SIMPLIFICATION assumée : le BFS calcule le chemin de l'ANCRE (coin
            // haut-gauche) sans connaître l'emprise. On avance donc le long de ce chemin et on s'arrête à la DERNIÈRE case
            // où l'emprise ENTIÈRE tient. Une grande figurine peut ainsi progresser moins loin qu'un 1×1, mais ne chevauche
            // jamais un mur ni une autre figurine.
            // ⚠ TRAVERSER N'EST PAS S'ARRÊTER (2026-10-31) : `$grille` est celle du PASSAGE — l'emprise y PASSE ; elle ne
            // s'ARRÊTE que là où `empriseOuSArreter()` le permet, sur la grille réelle. Avant, la case basse d'un Ogre
            // champion se posait sur un autre monstre (`GrandeFigurineTest`).
            // ⚠ ARRÊT AU PREMIER PAS QUI NE TIENT PLUS (2026-11-12) : la marche s'interrompt à la première case où l'emprise
            // ne passe plus. C'est pour cela que la publication teste le CHEMIN entier (`destinationsMonstreArene()`), pas la
            // seule arrivée.
            $e = $instance->monstre->emprise();
            $arrivee = null;

            for ($i = 0; $i < $pas; $i++) {
                if (! $grille->empriseLibre($chemin[$i]['x'], $chemin[$i]['y'], $e['l'], $e['h'])) {
                    break;
                }

                if ($this->empriseOuSArreter($quete, $reelle, $instance, $chemin[$i], $e)) {
                    $arrivee = $chemin[$i];
                }
            }
        } else {
            // Une figurine traversante (éthéré/agile) peut avoir un chemin qui PASSE par des cases occupées ou non
            // découvertes. Elle les traverse, mais ne s'y arrête pas : on recule jusqu'à la dernière case d'arrêt légale.
            $arrivee = $this->derniereCaseOuSArreter($quete, $instance, $chemin, $pas, $reelle);
        }

        if ($arrivee === null) {
            return $aucun;
        }

        // Sous-chemin réellement parcouru, jusqu'à l'arrivée incluse.
        $parcouru = [];

        foreach (array_slice($chemin, 0, $pas) as $c) {
            $parcouru[] = ['x' => (int) $c['x'], 'y' => (int) $c['y']];

            if ((int) $c['x'] === (int) $arrivee['x'] && (int) $c['y'] === (int) $arrivee['y']) {
                break;
            }
        }

        return ['chemin' => $parcouru, 'arrivee' => ['x' => (int) $arrivee['x'], 'y' => (int) $arrivee['y']]];
    }

    /**
     * MONSTER VS MONSTER (lot A9c) — la figure dirigée marche jusqu'à la case choisie (liste blanche :
     * `destinationsMonstreArene()`), par la marche ordinaire d'un monstre.
     *
     * @return array<string, mixed>
     */
    public function deplacerMonstreArene(Groupe $groupe, Quete $quete, InstanceMonstre $instance, int $x, int $y): array
    {
        $chemin = $this->destinationsMonstreArene($quete, $instance)["{$x},{$y}"] ?? null;

        if ($chemin === null) {
            throw ValidationException::withMessages(['parametres' => 'Cette case n\'est pas atteignable pour cette figure.']);
        }

        $nom = $instance->nomAffiche();
        $acteur = ['type' => 'monstre', 'id' => $instance->id, 'nom' => $nom];
        $grille = $this->grille($quete, exceptInstanceId: $instance->id, franchitAllies: true);
        $this->appliquerModeDeMarche($grille, $instance);
        $marche = $this->marcheVersLaCible($groupe, $quete, $instance, $grille, $chemin, $nom, $acteur);
        Journal::ajouter($groupe, 'action', $marche['deplacement'], $acteur);

        return $marche['deplacement'];
    }

    /**
     * MONSTER VS MONSTER (lot A9c) — les figures du camp ADVERSE que celle-ci peut frapper : au contact de son
     * emprise, en diagonale si elle frappe ainsi d'ordinaire (`attaque_diagonale`).
     *
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    public function ciblesMonstreArene(Quete $quete, InstanceMonstre $instance): \Illuminate\Support\Collection
    {
        if ($instance->position_x === null
            || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENCHAINE)
            || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_PARALYSE)) {
            return collect();
        }

        // VERSIONS À DISTANCE (Ogre Horde p. 8, roster du tournoi) : « Attack dice equal to their standard attack score
        // against any non-adjacent target in their line of sight. If their target is adjacent, they roll 1 Attack
        // die. » La ligne de tir est celle de l'archer du moteur (`tirerSiCibleEnVue()`) : une figure interposée la
        // coupe ; une grande figure se vise par une de ses cases.
        $tireur = $instance->monstre->portee === 'distance';
        $grille = $tireur ? $this->grille($quete, exceptInstanceId: $instance->id) : null;

        return $quete->instancesMonstres()->where('etat', 'actif')->whereNotNull('position_x')
            ->where('camp_arene', '!=', (string) $instance->camp_arene)->with('monstre')->orderBy('id')->get()
            ->filter(fn (InstanceMonstre $cible) => $this->auContactArene($instance, $cible)
                || ($grille !== null && $grille->ligneDeVueEmprise(
                    (int) $instance->position_x, (int) $instance->position_y,
                    (int) $cible->position_x, (int) $cible->position_y,
                    $cible->monstre->emprise()['l'], $cible->monstre->emprise()['h'],
                    figuresBloquent: true,
                )))
            ->values();
    }

    /**
     * MONSTER VS MONSTER — le motif d'un refus de frappe (2026-11-12, validation par combats d'agents). Un TIREUR qui ne
     * voit pas une cible hors contact le dit : « Cette figure n'est pas en ligne de vue. » (la ligne de tir manque, pas
     * la portée). Toute autre frappe refusée garde « Cette figure n'est pas à portée de frappe. ». Un seul endroit :
     * `frapperMonstreArene()` et `CombatMonstres::agir()` lisent la même réponse.
     */
    public function motifRefusFrappeArene(InstanceMonstre $instance, int $cibleId): string
    {
        $cible = InstanceMonstre::find($cibleId);

        if ($cible !== null && $instance->monstre->aDistance() && ! $this->auContactArene($instance, $cible)) {
            return 'Cette figure n\'est pas en ligne de vue.';
        }

        return 'Cette figure n\'est pas à portée de frappe.';
    }

    /** MONSTER VS MONSTER : les deux figures se touchent-elles (diagonale si l'attaquant frappe ainsi d'ordinaire) ? */
    public function auContactArene(InstanceMonstre $instance, InstanceMonstre $cible): bool
    {
        $diagonales = $this->dread->aCapacite($instance, 'attaque_diagonale');

        return collect($instance->cases())->contains(fn (array $c) => $cible->touche($c['x'], $c['y'], $diagonales));
    }

    /**
     * MONSTER VS MONSTER (lot A9c) — la figure dirigée frappe une figure adverse de la liste blanche
     * (`ciblesMonstreArene()`).
     *
     * @return array<string, mixed>
     */
    public function frapperMonstreArene(Groupe $groupe, Quete $quete, InstanceMonstre $instance, int $cibleId): array
    {
        $cible = $this->ciblesMonstreArene($quete, $instance)->firstWhere('id', $cibleId);

        if ($cible === null) {
            throw ValidationException::withMessages(['parametres' => $this->motifRefusFrappeArene($instance, $cibleId)]);
        }

        // Au contact : son attaque de mêlée (1 dé pour une version à distance) ; hors contact : un TIR, aux dés de tir.
        $auContact = $this->auContactArene($instance, $cible);
        $des = $auContact ? null : ($instance->attaqueDistanceEffective() ?? $instance->attaqueEffective());

        $coup = $this->coupEntreMonstres($instance, $cible, $des);
        $payload = [
            'type' => 'attaque_mvm', 'attaquant' => $instance->nomAffiche(), 'cible' => $cible->nomAffiche(),
            'cible_id' => (int) $cible->id, 'portee' => $auContact ? 'corps_a_corps' : 'distance', ...$coup,
        ];
        Journal::ajouter($groupe, 'action', $payload, ['type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche()]);

        return $payload;
    }

    /** ARÈNE : figures du Defender actives, révélées, libres, qui n'ont pas encore joué ce round. */
    private function monstresAActiverEnArene(Quete $quete): int
    {
        return $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->whereNull('controle_par')->where('active_ce_round', false)->count();
    }

    /**
     * Phase des monstres SCRIPTÉS (C2), résolue par le moteur : chaque
     * monstre actif rejoint le héros debout le plus proche (déplacement fixe
     * du catalogue, chemin orthogonal) puis attaque s'il est adjacent.
     * Termine le tour : a_joue est réinitialisé (nouveau tour des héros).
     *
     * @return array<string, mixed>
     */
    private function phaseMonstres(Groupe $groupe, Quete $quete, int $profondeur = 0, ?int $limite = null): array
    {
        $actions = [];

        // MODE ARÈNE (lot T2) : la phase de Zargon est découpée en activations. Les effets « au début du tour de
        // Zargon » se jouent une fois par round, à sa PREMIÈRE activation ; `$limite` borne le nombre de figures
        // activées tant que le Challenger a encore quelqu'un à activer.
        $arene = $groupe->estEnTournoi();
        $debutDeRound = ! $arene || ! $quete->instancesMonstres()->where('active_ce_round', true)->exists();
        $activees = 0;

        if ($debutDeRound) {

            // DÉBUT DU TOUR DU MJ (lot K5a, déclencheur de note `tour_du_mj`) : le compteur avance, PUIS les notes qui
            // l'attendent jouent — avant le moindre monstre, pour qu'une figure apparue ou une porte ouverte par la note
            // soit déjà là quand Zargon joue. `quetes.tours_mj` : une colonne, jamais le cache.
            // Quête CONSTRUITE seulement (mode classique) : une quête RPG ou d'arène n'écrit rien de neuf (René, 2026-11-17).
            if ($quete->estConstruite()) {
                $quete->increment('tours_mj');
                app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::TOUR_DU_MJ, ['tour' => (int) $quete->tours_mj]);

                // ACTIVATION DES SALLES (lot E2, F9528 q. 10) : un dé rouge, une ou deux salles se lèvent et jouent ce tour.
                app(\App\Partie\Classique\ActivationSalles::class)->auTourDuMJ($groupe, $quete->fresh());

                // EMBUSCADES (lot E2, G1504 p. 4) : « On Zargon's turn, they replace all hidden Ambush monsters with their model ».
                app(\App\Partie\Classique\EmbuscadesClassiques::class)->auTourDuMJ($groupe, $quete->fresh());

                // Lot E2 (F9528 q. 6 B) : chaque héros debout, sur le plateau, au moment où le MJ prend la main.
                foreach ($quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->with('personnage')->get() as $present) {
                    if ($present->personnage === null) {
                        continue;
                    }
                    $caseHeros = ['x' => (int) $present->position_x, 'y' => (int) $present->position_y];
                    app(NotesDeQuete::class)->signaler($quete->fresh(), MotsClesQuete::HEROS_AU_TOUR_DU_MJ,
                        ['case' => $caseHeros, 'salle' => $this->salleA($quete, $caseHeros['x'], $caseHeros['y'])], $present->personnage);
                }
            }

            // GRÉSIL AVEUGLANT (*Blinding Sleet*, Storm Master) : « until the start
            // of Zargon's next turn » — le grésil tombe ICI, avant que le moindre
            // monstre ne joue, et la chute est ANNONCÉE (un effet qui s'arrête en
            // silence est aussi muet qu'un effet qui commence en silence).
            $levees = $this->sorts->leverConditionsDeDebutDeTourMJ($quete);

            if ($levees !== []) {
                $noms = Personnage::whereIn('id', array_column($levees, 'personnage_id'))->pluck('nom', 'id');
                $payload = [
                    'type' => 'conditions_levees',
                    'levees' => array_map(fn (array $l) => $l + ['nom' => (string) ($noms[$l['personnage_id']] ?? 'Un héros')], $levees),
                ];
                Journal::ajouter($groupe, 'action', $payload);
                $actions[] = $payload;
            }

            // TERROR (Magrian) : aucune Terreur ne survit à la phase des héros. Filet au début du tour du MJ, annoncé par
            // `MoteurSorts::leverTerreurs()` — la levée normale se fait à la fin du tour du héros désigné (`marquerCreneau()`).
            $this->sorts->leverTerreurs($quete);

            // FIREBURST TRAP (Wizards of Morcar, doc 18 §5/§9) : « the beginning
            // of Zargon's turn » — EN TOUT PREMIER, avant le moindre monstre
            // scripté, tout jeton amorcé explose (zone entière, héros ET
            // monstres, défense normale). Voir `MoteurPieges::explosionsFireburstEnAttente()`.
            foreach ($this->pieges->explosionsFireburstEnAttente($groupe, $quete) as $explosion) {
                $actions[] = $explosion;
            }

            // DANGERS MOBILES AUTONOMES (2026-10-23) : le rocher roule et la brume glisse AU TOUR DU MJ, avant le moindre monstre,
            // à la même place que le Fireburst. `MoteurDanger::avancer()` est le seul point de passage de leur mouvement.
            foreach (app(MoteurDanger::class)->avancer($groupe, $quete) as $danger) {
                $actions[] = $danger;
            }

            // LES LOUPS-GAROUS jouent AVANT les créatures de Zargon, par ordre de héros (F7539 p. 10 : « Zargon controls
            // them as a monster for one turn »). Leur tour est celui de la couture `HerosJoueParLeMj` — pas une seconde
            // marche —, et chacun de leurs gestes est journalisé par `MaledictionLoupGarou::jouerLoups()`.
            foreach (app(MaledictionLoupGarou::class)->jouerLoups($groupe, $quete) as $geste) {
                $actions[] = $geste;
            }

            // SHIFT REALITY (Magrian, Rise of the Dread Moon p. 33) : « Use at the start of Zargon's turn. Magrian casts one
            // Dread spell it knows. » Au début du tour du MJ, comme le Fireburst et les dangers : la figure lance UN sort de son
            // répertoire, une fois par rencontre (`MoteurDread::realiteDecalee()`, qui porte le choix et le budget du sort).
            $cibles = $this->ciblesDesMonstres($quete);

            foreach ($quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
                ->whereNull('controle_par')->with('monstre')->orderBy('id')->get() as $figure) {
                foreach ($this->dread->realiteDecalee($groupe, $quete, $figure, $cibles) as $geste) {
                    $actions[] = $geste;
                }
            }

        }

        // ⚠ `whereNull('controle_par')` : un sbire enrôlé par la *Baguette d'Os*
        // a déjà joué, du côté des héros. Sans ce filtre il jouerait DEUX fois
        // dans le même round, dont une contre ceux qu'il vient d'aider.
        // Ids des monstres qui ont DÉJÀ joué dans cette phase : lu par *Orc
        // Berserker* (« may not be cast on an Orc that has already moved or
        // attacked », `MoteurDread::definirMonstresDejaJoues()`), et ce qui
        // empêche une créature qui a joué DEUX fois de jouer une troisième
        // quand la boucle l'atteint.
        $dejaJoues = [];

        // ERRANT en attente de la réponse d'un Chevalier (défi du surgissement, 2026-10-16) :
        // sa frappe est DUE et sera donnée à la réponse. Il ne joue donc pas ce tour-ci —
        // ce serait frapper deux fois, ou frapper avant que le défi ne soit tranché.
        $enAttenteDeDefi = $this->reactions->instancesEnAttenteDeDefi($quete);

        foreach ($quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->whereNull('controle_par')->with('monstre')->orderBy('id')->get() as $instance) {
            if (in_array((int) $instance->id, $dejaJoues, true)
                || in_array((int) $instance->id, $enAttenteDeDefi, true)) {
                continue;
            }

            // ARÈNE : une figure qui porte son jeton a joué ce round ; et le Defender n'active qu'UNE figure par
            // relais tant que le Challenger a encore quelqu'un à activer (sinon il enchaîne toutes les siennes).
            if ($arene) {
                if ($instance->fresh()?->active_ce_round) {
                    continue;
                }

                if ($limite !== null && $activees >= $limite && app(OrdreDuTour::class)->acteurActif($groupe->fresh()) !== null) {
                    break;
                }
            }

            // PASSIF (Kellar's Keep lot C, Witch Lord q. 5) : une figure qui DORT ne joue pas. Le seul éveil qui se
            // joue à SON tour du MJ est `groupe_dans_la_salle` (tous les héros réunis dans sa salle) : annoncé, puis
            // la figure joue ce tour-ci. Les autres éveils se sont joués pendant les actions des héros.
            if ($this->dormants->estDormant($instance)) {
                $reveil = $this->dormants->reveilDuTourMJ($quete, $instance);

                if ($reveil === null) {
                    continue;
                }

                Journal::ajouter($groupe, 'action', $reveil, ['type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche()]);
                $actions[] = $reveil;
            }

            // LA BATAILLE (mode classique, lot E2 — First Light q. 6) : les guerriers que dirigent les héros ne jouent pas pour
            // Zargon ; ceux de son camp vont chercher le guerrier dirigé le plus proche (`Classique\Bataille`).
            if ($quete->estConstruite() && \App\Partie\Classique\Bataille::enCours($quete) !== null) {
                if (\App\Partie\Classique\Bataille::dirigeeParLesHeros($quete, $instance)) {
                    continue;
                }
                if (\App\Partie\Classique\Bataille::duCampDeZargon($quete, $instance)) {
                    $coup = app(\App\Partie\Classique\Bataille::class)->tourDeZargon($groupe, $quete, $instance->fresh());
                    $dejaJoues[] = (int) $instance->id;
                    if ($coup !== null) {
                        Journal::ajouter($groupe, 'combat', $coup, ['type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche()]);
                        $actions[] = $coup;
                    }

                    continue;
                }
            }

            $this->dread->definirMonstresDejaJoues($dejaJoues);

            $cibles = $this->ciblesDesMonstres($quete);

            if ($cibles->isEmpty() && $this->alliesCiblables($quete)->isEmpty()) {
                break; // plus personne debout (ou tout le monde est caché), allié compris
            }

            // FAVEUR « Hold the Line » (Hopekins Rest) : position AVANT le
            // tour du monstre, comparée après coup — voir juste plus bas.
            $avantMonstre = ['x' => $instance->position_x, 'y' => $instance->position_y];

            // TROPHÉES (lot T4, décision de René 2026-11-09) : une figure BLESSÉE qui s'active boit une potion de la
            // réserve du Defender avant de jouer.
            if ($arene) {
                app(\App\Partie\Arene\TropheesArene::class)->potionDuDefender($groupe, $quete, $instance);
            }

            // RELU avant son tour (2026-11-27) : la liste a été chargée en tête de phase, et un monstre qui a joué avant lui a
            // pu le changer — *Sharpen Blades* (« +1 dé d'attaque aux orques de la salle », `buff_attaque`) n'était jamais vu
            // par l'orque qui jouait APRÈS le lanceur. Le dé de flanc donné à tort à tout monstre le masquait.
            $instance->refresh();

            $resultatMonstre = $this->jouerMonstre($groupe, $quete, $instance, $cibles);
            $dejaJoues[] = (int) $instance->id;

            if ($arene) {
                $instance->newQuery()->whereKey($instance->id)->update(['active_ce_round' => true]);
                $activees++;
                // …et elle ramasse sous toute son emprise en finissant son activation.
                app(\App\Partie\Arene\TropheesArene::class)->ramasserMonstre($groupe, $quete, $instance->fresh()->load('monstre'));
            }

            // Si le monstre a joué plusieurs actions (p. ex. régénération + sort/attaque),
            // elles sont encapsulées sous 'type'='actions_composites' → on les étale.
            if (($resultatMonstre['type'] ?? null) === 'actions_composites') {
                foreach ($resultatMonstre['actions'] as $action) {
                    $actions[] = $action;
                }
            } else {
                $actions[] = $resultatMonstre;
            }

            // BLOOMROT SCION : « At the end of the Bloomrot Scion's turn, place one Tendril in an
            // unoccupied square as close as possible to the Bloomrot Scion » (F9907 p. 39). Posée
            // APRÈS son tour, annoncée ; la boucle ci-dessus a chargé sa liste avant, la Vrille ne
            // joue donc qu'au round suivant — « placed », pas « activated ».
            $vrille = app(AdversairesDelthrak::class)->vrilleEnFinDeTour($groupe, $quete, $instance->fresh()->load('monstre'));

            if ($vrille !== null) {
                $actions[] = $vrille;
            }

            // ACTIVATION IMMÉDIATE (`activation_immediate`) : *Call Orcs* /
            // *Call Goblins* (« they may move and attack immediately unless they
            // have already done so this turn ») posent des créatures qui jouent
            // TOUT DE SUITE, à la suite du lanceur ; *Orc Berserker* donne à un
            // orque son id DEUX fois — « moves and attacks twice on this turn
            // only ». Chaque id est un tour complet (déplacement + attaque).
            foreach ($this->activationsImmediates($resultatMonstre) as $idActive) {
                $active = $quete->instancesMonstres()->whereKey($idActive)
                    ->where('etat', 'actif')->where('revele', true)->with('monstre')->first();
                $ciblesActive = $this->ciblesDesMonstres($quete);

                if ($active === null || $ciblesActive->isEmpty()) {
                    continue;
                }

                $this->dread->definirMonstresDejaJoues($dejaJoues);
                $actionActive = $this->jouerMonstre($groupe, $quete, $active, $ciblesActive);
                $dejaJoues[] = (int) $active->id;

                foreach (($actionActive['type'] ?? null) === 'actions_composites' ? $actionActive['actions'] : [$actionActive] as $action) {
                    $actions[] = $action;
                }
            }

            $instanceApres = $instance->fresh();

            // FAVEUR « Hold the Line » (suite) : chaque héros porteur qui
            // avait ce monstre à portée de 8 cases avant son tour, et plus
            // après, tente une attaque d'opportunité sur sa retraite — la
            // SEULE exception nommée à C3 (aucune attaque d'opportunité).
            foreach ($this->faveurs->tenterHoldTheLine($groupe, $quete, $instanceApres, $avantMonstre) as $action) {
                $actions[] = $action;
            }

            // TOUCHER DU BRASIER : « an additional 2 Body Points of damage AT
            // THE END OF ITS NEXT TURN ». La braise tombe ici, une fois, et
            // s'éteint — c'est ce qui la distingue du jeton de Rejeton, qui lui
            // ronge tous les tours.
            $braise = $this->consumerBraise($groupe, $instanceApres);

            if ($braise !== null) {
                $actions[] = $braise;
            }

            // COMBATTANT SEUL (lot T5) : le dernier héros debout, son activation jouée, prend une manœuvre de base
            // après CHAQUE activation du Defender — il reprend la main, l'enchaînement s'interrompt.
            if ($arene && app(\App\Partie\Arene\ManoeuvreSolo::class)->ouvrirPourChallenger($groupe, $quete)) {
                $actions[] = ['type' => 'manoeuvre_solo', 'camp' => \App\Partie\Arene\TropheesArene::CHALLENGER,
                    'nom' => (string) app(\App\Partie\Arene\ManoeuvreSolo::class)->challengerSolo($groupe, $quete)?->personnage?->nom,
                    'geste' => 'ouverte'];

                break;
            }
        }

        // LA ZONE HORS DU PLATEAU (lot E2, G0052 q. 2 B) : après les figures du plateau, celles de la zone frappent le héros
        // posté sur sa case, ou entrent par elle et jouent. Quête construite seulement ; jamais en arène.
        if (! $arene && \App\Partie\Classique\ReserveHorsPlateau::regle($quete) !== null) {
            foreach ($this->jouerLaReserve($groupe, $quete, $dejaJoues) as $action) {
                $actions[] = $action;
            }
        }

        // ARÈNE : tant qu'un héros a encore la main, l'activation alternée continue — la main revient au Challenger.
        // Sinon le Defender vient de jouer tout ce qu'il pouvait (sans limite, `relaisArene()`) : le round se referme,
        // et c'est `ouvrirNouveauTour()` qui constate une éventuelle défaite (tous les héros à terre).
        if ($arene && app(OrdreDuTour::class)->acteurActif($groupe->fresh()) !== null) {
            return ['actions' => $actions];
        }

        // FIN DU TOUR DE ZARGON : chaque loup reprend sa forme humaine (F7539 p. 10, « At the end of Zargon's turn,
        // the wolf transforms back into the hero »). Avant l'ouverture du round suivant, qui relance les dés de
        // la malédiction : un héros qui n'a pas repris sa forme ne lancerait rien et ne jouerait jamais.
        foreach (app(MaledictionLoupGarou::class)->reprendreForme($groupe, $quete) as $retour) {
            $actions[] = $retour;
        }

        $verdict = $this->ouvrirNouveauTour($groupe, $quete, $actions);

        if ($verdict === self::CHUTE_TPK) {
            return ['actions' => $actions];
        }

        // SUSPENDU : tout le monde est à terre, mais une réaction attend encore
        // une réponse qui peut relever quelqu'un. On ne conclut pas.
        if ($verdict === self::CHUTE_SUSPENDUE) {
            return ['actions' => $actions, 'tpk_suspendu' => true];
        }

        // ROUND OUVERT SANS AUCUN HÉROS QUI PUISSE AGIR. Un héros qui perd son tour à l'ouverture — gelé par un
        // *Mind Lock* (`VerrouMental::ouvrirTour()`), étourdi par *Tourmente* (`consommerTourPerdu()`), transformé
        // en loup (`MaledictionLoupGarou::ouvrirTour()`) — a son créneau consommé. S'il était le SEUL, aucun menu ne
        // s'ouvre, et rien ne déclenche la phase suivante : le groupe restait figé, sans erreur. Une phase des
        // héros vide est une phase de Zargon de plus : elle se rejoue, bornée par `ROUNDS_SANS_HEROS_MAX`.
        // ⚠ Une seule garde, lue sur l'état (`personneNePeutJouer()`), et jamais tant qu'un héros ou un allié
        // peut encore agir : un gelé dont le compagnon est libre ne fait rejouer personne.
        if ($profondeur < self::ROUNDS_SANS_HEROS_MAX && $this->personneNePeutJouer($groupe, $quete)) {
            return $this->rejouerPhaseMonstres($groupe, $quete, $actions, $profondeur);
        }

        // ARÈNE : le Defender ouvre CHAQUE round (« the Defender team starts », p. 16) — une figure s'active avant que
        // le Challenger ne reprenne la main.
        if ($arene && $profondeur < self::ROUNDS_SANS_HEROS_MAX && $quete->fresh()?->etat === 'en_cours'
            && $quete->instancesMonstres()->where('etat', 'actif')->exists()) {
            $suite = $this->phaseMonstres($groupe->fresh(), $quete->fresh(), $profondeur + 1, 1);

            return [...$suite, 'actions' => [...$actions, ...$suite['actions']]];
        }

        return ['actions' => $actions];
    }

    /**
     * Zargon joue UN TOUR DE PLUS : le round vient de s'ouvrir sans que personne (ni allié) puisse agir, donc
     * ni menu à montrer ni phase suivante à déclencher. C'est déjà la règle du loup-garou (F7539 p. 10 — « on
     * Zargon's next turn » : son tour est celui de Zargon, pas celui du joueur). L'annonce `phase_rejouee` rejoint
     * les actions du round, puis la phase des monstres se rejoue, profondeur + 1 — bornée par `ROUNDS_SANS_HEROS_MAX`.
     *
     * @param  list<mixed>  $actions  ce qui s'est joué dans le round qui vient de s'ouvrir
     * @return array<string, mixed>  la phase rejouée, `actions` = tout ce qui s'est joué (round et rejeu)
     */
    private function rejouerPhaseMonstres(Groupe $groupe, Quete $quete, array $actions, int $profondeur): array
    {
        $annonce = ['type' => 'phase_rejouee'];
        Journal::ajouter($groupe, 'action', $annonce);
        $actions[] = $annonce;

        $suite = $this->phaseMonstres($groupe->fresh(), $quete->fresh(), $profondeur + 1);

        return [...$suite, 'actions' => [...$actions, ...$suite['actions']]];
    }

    /**
     * Personne ne peut-il agir à l'instant, dans une quête en cours ? Aucun héros debout n'a la main, et aucun
     * allié qu'un héros contrôle non plus.
     *
     * LE prédicat de la garde de round, et le seul. C'est déjà la question du menu : `MenuCourant::pour()` ne
     * sert un menu qu'à l'acteur que `OrdreDuTour::acteurActif()` désigne. Vrai ⇔ aucun menu ne s'ouvrira, et
     * rien ne déclenchera la phase suivante. Une liste de CAUSES (gel, Étourdi, loup) laissait sortir la
     * première cause qu'elle ne nommait pas — l'Étourdi, précisément.
     *
     * ⚠ Un allié dont le héros a perdu son tour compte comme « quelqu'un peut agir » : il reçoit son menu
     * (`GenererMenu::allieEnAttenteDe()`), donc le groupe ne se fige pas. Écart nommé avec le loup, qui consomme
     * aussi son allié (`MaledictionLoupGarou::ouvrirTour()`) — `docs/regles/combat-et-tour.md`.
     */
    private function personneNePeutJouer(Groupe $groupe, Quete $quete): bool
    {
        return $quete->fresh()?->etat === 'en_cours'
            && app(OrdreDuTour::class)->acteurActif($groupe->fresh()) === null;
    }

    /**
     * OUVRE LE TOUR SUIVANT : créneaux remis à zéro, buffs `prochain_tour`
     * expirés, durées décrémentées, journal, puis snapshot.
     *
     * ⚠ Extraite de `phaseMonstres()` le 2026-08-15, parce qu'un DONJON
     * NETTOYÉ n'a pas de phase de monstres — et n'ouvrait donc plus jamais de
     * tour. Les deux chemins « plus aucun monstre actif » retournaient
     * directement vers `donjonNettoye()`, si bien que le dernier héros à
     * terminer son tour après la mort du dernier monstre laissait le groupe
     * avec `a_joue = true` partout, définitivement : `GenererMenu` ne produit
     * rien pour un héros qui a joué, et `quitter_donjon` n'est offert que tant
     * qu'il ne l'a pas fait. Plus un seul menu, aucune erreur, aucune
     * récupération possible depuis un téléphone — un gel silencieux, trouvé en
     * partie réelle par la joueuse elfe.
     *
     * @return string verdict de chute (`debout` / `suspendu` / `tpk`)
     */
    /**
     * RELÈVEMENT PAR LE CORPS — le mode Story de *Jungles of Delthrak* (livret
     * F9907 p. 5). Décision de René du 2026-10-09 : on garde « tombé, jamais mort »
     * et on ajoute ce qui manque au mode Story, sans réglage ni mort permanente.
     *
     * « Incapacitated heroes gain 1 Body Point if Zargon has no monsters active and
     * at least one other hero is not incapacitated. » Le livret ne dit PAS à quel
     * moment : c'est ici, à l'OUVERTURE DU ROUND — après la phase de Zargon, avant
     * que les héros ne jouent. C'est le moment où `ouvrirTourDesHeros()` place déjà
     * ce qui se joue « au début du tour » (ruptures, tour perdu), et le seul où les
     * deux conditions sont connues : les monstres ont fini d'agir. Décision
     * d'interprétation, écrite ici et dans docs/regles/vocabulaires-effets.md.
     *
     * - « Zargon has no monsters active » : la définition de la fin de combat
     *   ({@see self::combatTermine()} — ni vaincu, ni dormant derrière une porte close).
     * - « at least one other hero is not incapacitated » : un héros DEBOUT. Évaluée
     *   une seule fois, avant le premier relèvement : relever un héros ne peut que la
     *   garder vraie, jamais la rendre fausse.
     *
     * Un héros qui gagne ce point SE RELÈVE — `tombe` repasse à faux, comme au
     * relèvement d'un compagnon ({@see self::resoudreRelever()}), et c'est
     * `EtatPersonnageQuete::booted()` qui annonce la scène « se relève ». Un groupe
     * entièrement à terre ne reçoit RIEN : c'est le TPK, et le livret le dit (« they've
     * died in their attempt to complete the quest »).
     *
     * ⚠ Un héros à terre peut garder des PV (il est tombé dans la roche, un piège…) :
     * le point s'y ajoute, plafonné au maximum — le livret ne parle pas de 0 PV.
     *
     * @return list<array<string, mixed>>
     */
    private function relevementsStory(Groupe $groupe, Quete $quete): array
    {
        // HEROIC (lot H1) et STANDARD (lot K6) : pas de relèvement par le corps — c'est le mode Story qui le donne (F9907
        // p. 8-9) ; en Standard, un héros à terre est déjà mort (`MortHeroic::mortsStandard()`).
        if ($groupe->estHeroic() || $groupe->estStandard()) {
            return [];
        }

        if (! $this->combatTermine($quete)) {
            return [];
        }

        if (! $quete->etatsPersonnages()->where('tombe', false)->exists()) {
            return [];
        }

        $payloads = [];

        foreach ($quete->etatsPersonnages()->where('tombe', true)->with('personnage')->get() as $etat) {
            $heros = $etat->personnage;

            if ($heros === null) {
                continue;
            }

            $heros->update(['pv_body' => min(
                (int) $heros->pv_body_max,
                (int) $heros->pv_body + 1,
            )]);
            $etat->update(['tombe' => false]);

            $payload = [
                'type' => 'regain_corps',
                'personnage_id' => $heros->id,
                'nom' => $heros->nom,
                'pv_body' => (int) $heros->fresh()->pv_body,
                'releve' => true,
            ];

            // Journalisé comme le sont les ruptures de `ouvrirTourDesHeros()` : le
            // journal est la trace durable, la liste renvoyée est ce que la table
            // lit tout de suite.
            Journal::ajouter($groupe, 'action', $payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    /**
     * Ce qui se joue AU DÉBUT DU TOUR de chaque héros — deux règles, toutes
     * deux venues des cartes de Dread (doc 09 §4bis).
     *
     * 1. **Les ruptures.** Cinq cartes portent la même phrase : « The spell can
     *    be broken immediately or ON A FUTURE TURN by the hero rolling 1 red
     *    die for each of their Mind Points. If a 6 is rolled, the spell is
     *    broken. » Sans ce jet, *Sommeil*, *Commandement*, *Frayeur*, la *Nuée
     *    d'Effroi* et le *Choc Mental* seraient définitifs — c'est exactement le
     *    défaut que le Sommeil des monstres portait avant le 2026-09-02, et il
     *    est bien pire côté héros : un dormeur qui ne se réveille jamais est un
     *    joueur qui repose son téléphone.
     *
     * 2. **Le tour perdu.** *Tourmente* (carte *Tempest*) : « That hero then
     *    misses their next turn. » `perd_prochain_tour` vivait au catalogue sans
     *    lecteur depuis la création de la table.
     *
     * ⚠ Tout est JOURNALISÉ. Un jet de dés que personne ne voit est un jet qui
     * n'a pas eu lieu pour la table — même exigence que pour les jetons de
     * Rejeton et l'avertissement de piège de l'Explorateur : un effet
     * automatique que rien n'annonce est injouable.
     *
     * ⚠ Un héros À TERRE ne tente rien : il ne joue pas de tour, donc aucun tour
     * ne commence pour lui. Le laisser rouler lui offrirait une libération
     * gratuite pendant qu'il attend d'être relevé.
     */
    /**
     * TERROR (Magrian, Rise of the Dread Moon p. 33) : « Use at the start of any one hero's turn. For the remainder of
     * that hero's turn, Magrian cannot be the target of spells or attacks. » Le MJ la pose au début du tour du PREMIER
     * héros (ordre de la liste des états) qui a une figure capable de Terror en vue — une fois par rencontre (capacité
     * `terreur`, `reactions_defense`). Liée à ce héros (`MoteurSorts::poserTerreur()`), levée à la fin de SON tour.
     * Annoncée : un effet automatique que rien n'annonce est injouable.
     *
     * @return list<array<string, mixed>>
     */
    private function terreurDuDebutDeTour(Groupe $groupe, Quete $quete): array
    {
        $figures = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->whereNull('controle_par')->with('monstre')->orderBy('id')->get()
            ->filter(fn (InstanceMonstre $figure) => $figure->reactionDisponible(\App\Engine\MotsClesReactionMj::TERREUR));

        if ($figures->isEmpty()) {
            return [];
        }

        foreach ($quete->etatsPersonnages()->with('personnage')->orderBy('id')->get() as $etat) {
            if ($etat->personnage === null || $etat->tombe) {
                continue;
            }

            foreach ($figures as $figure) {
                if (! $this->dread->voitLeHeros($quete, $figure, $etat)) {
                    continue;
                }

                $this->sorts->poserTerreur($figure, $etat->personnage);
                $figure->consommerReaction(\App\Engine\MotsClesReactionMj::TERREUR);

                $payload = [
                    'type' => 'reaction_monstre',
                    'instance_id' => (int) $figure->id,
                    'nom' => $figure->nomAffiche(),
                    'mecanique' => \App\Engine\MotsClesReactionMj::TERREUR,
                    'cible' => ['personnage_id' => (int) $etat->personnage->id, 'nom' => $etat->personnage->nom],
                ];

                Journal::ajouter($groupe, 'combat', $payload);

                return [$payload];
            }
        }

        return [];
    }

    private function ouvrirTourDesHeros(Groupe $groupe, Quete $quete): array
    {
        // TERROR (Magrian) : début du tour du héros désigné, avant toute autre marque de ce début de tour.
        $payloads = $this->terreurDuDebutDeTour($groupe, $quete);
        foreach ($quete->etatsPersonnages()->with('personnage')->get() as $etat) {
            $personnage = $etat->personnage;

            if ($personnage === null || $etat->tombe) {
                continue;
            }

            // MALÉDICTION DU LOUP-GAROU (F7539 p. 10) : « At the start of every turn, the hero must roll two red
            // dice » — le premier des effets de début de tour. 10 à 12 : le héros se transforme, son tour est
            // perdu, et le loup jouera au tour de Zargon (`MaledictionLoupGarou::jouerLoups()`). Le jet est
            // annoncé dans tous les cas : un jet que personne ne voit n'a pas eu lieu.
            foreach (app(MaledictionLoupGarou::class)->ouvrirTour($etat) as $jetMalediction) {
                Journal::ajouter($groupe, 'action', $jetMalediction);
                $payloads[] = $jetMalediction;
            }

            foreach ($this->sorts->conditionsARompre($personnage) as $nomCondition) {
                $jet = $this->sorts->tenterRuptureHeros($personnage, $nomCondition);

                $payload = [
                    'type' => 'rupture_sort_dread',
                    'personnage_id' => $personnage->id,
                    'nom' => $personnage->nom,
                    'condition' => $nomCondition,
                    'rompu' => $jet['rompu'],
                    'faces' => $jet['faces'],
                    'seuil' => $jet['seuil'],
                ];

                Journal::ajouter($groupe, 'action', $payload);
                $payloads[] = $payload;
            }

            // MIND LOCK (*Against the Ogre Horde* p. 10) : le héros GELÉ perd son tour, rend une carte à son
            // Sorcier et tente de briser l'emprise (3 crânes ou plus). Même crochet que l'Étourdi juste
            // dessous : le payload remonte dans `$actions`, un jet que personne ne voit n'a pas eu lieu.
            // `VerrouMental::ouvrirTour()` lève aussi une condition ORPHELINE (gel resté d'une quête close).
            $gel = app(VerrouMental::class)->ouvrirTour($groupe, $etat);

            if ($gel !== null) {
                $payloads[] = $gel;

                continue;
            }

            if ($this->sorts->consommerTourPerdu($personnage)) {
                // Le créneau est marqué consommé plutôt qu'interdit : le menu
                // ne s'ouvre pas pour un héros qui a joué, et la phase des
                // monstres n'attend pas après lui. C'est la même écriture que
                // `saute_tour` côté monstre, un tour perdu et non un état.
                $etat->update(['a_joue' => true, 'a_deplace' => true, 'a_agi' => true]);

                $payload = [
                    'type' => 'tour_perdu',
                    'personnage_id' => $personnage->id,
                    'nom' => $personnage->nom,
                    'cause' => 'Étourdi',
                ];

                Journal::ajouter($groupe, 'action', $payload);
                $payloads[] = $payload;
            }
        }

        return $payloads;
    }

    /**
     * LA ZONE HORS DU PLATEAU au tour de Zargon (lot E2, *Prophecy of Telor* q. 2 — `Classique\ReserveHorsPlateau`) :
     * « If a hero stands on the square marked C, you may attack them » — UNE figure de la zone frappe le héros debout sur la
     * case (la frappe ordinaire d'un monstre, `resoudreAttaqueMonstre()`) ; sinon, tant que la case est libre, la première
     * figure de la zone y entre (annoncé) puis joue son tour comme toute figure. Elle s'arrête quand la zone est vide, que la
     * case reste prise, ou que plus personne n'est debout.
     *
     * @param  list<int>  $dejaJoues
     * @return list<array<string, mixed>>
     */
    private function jouerLaReserve(Groupe $groupe, Quete $quete, array &$dejaJoues): array
    {
        $reserve = app(\App\Partie\Classique\ReserveHorsPlateau::class);
        $actions = [];

        if (($heros = $reserve->herosSurLaCase($quete)) !== null) {
            $figure = $reserve->figures($quete)->first();
            if ($figure !== null && $heros->personnage !== null) {
                $nom = $figure->nomAffiche();
                $acteur = ['type' => 'monstre', 'id' => $figure->id, 'nom' => $nom];
                $actions[] = ['depuis_reserve' => true, ...$this->resoudreAttaqueMonstre($groupe, $figure, $heros, $figure->attaqueEffective(), $acteur, $nom)];
            }

            return $actions;
        }

        while (($figure = $reserve->entrer($quete)) !== null) {
            $entree = ['type' => 'reserve_entree', 'monstre' => $figure->nomAffiche(), 'instance_id' => (int) $figure->id,
                'x' => (int) $figure->position_x, 'y' => (int) $figure->position_y, 'restants' => $reserve->figures($quete)->count()];
            Journal::ajouter($groupe, 'action', $entree, ['type' => 'monstre', 'id' => $figure->id, 'nom' => $figure->nomAffiche()]);
            $actions[] = $entree;

            $cibles = $this->ciblesDesMonstres($quete);
            if ($cibles->isEmpty()) {
                break;
            }
            $this->dread->definirMonstresDejaJoues($dejaJoues);
            $resultat = $this->jouerMonstre($groupe, $quete, $figure, $cibles);
            $dejaJoues[] = (int) $figure->id;
            foreach (($resultat['type'] ?? null) === 'actions_composites' ? $resultat['actions'] : [$resultat] as $action) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    private function ouvrirNouveauTour(Groupe $groupe, Quete $quete, array &$actions = []): string
    {
        // Filet du Breuvage (2026-10-17) : un héros dont le tour s'est refermé SANS
        // « Terminer le tour » (tombé en plein tour) n'a jamais passé par `marquerCreneau()`.
        // Sa gorgée non suivie d'une frappe se dissipe ici, avant que la remise à zéro ne
        // l'efface sans un mot.
        foreach ($quete->etatsPersonnages()->with('personnage')->get() as $etatTour) {
            app(MoteurPotions::class)->dissiperBreuvageNonUtilise($etatTour);
        }

        // ANNEAU DE SORT : la manche se rouvre, le premier tour est passé — la déclaration ne se fait plus.
        app(MoteurAnneauDeSort::class)->fermerFenetres($quete);

        // Nouveau tour : les héros debout rejouent (l'initiative reste figée, C1).
        // Créneaux remis à zéro + on relancera le d6 de déplacement.
        $quete->etatsPersonnages()->update([
            'a_joue' => false, 'a_deplace' => false, 'a_agi' => false,
            'deplacement_tour' => null, 'deplacement_restant' => null,
            'bonus_sort_utilise' => false,
            'manoeuvre_arene' => false,
            'attaque_supplementaire' => false,
            // Capacités « once per turn » (Ambidextrie, Sixième sens…) : leur
            // compteur est le seul qui doive être remis à zéro à la main, les
            // « once per quest » mourant avec l'état de quête.
            'capacites_tour' => null,
        ]);

        // Même remise à zéro pour les ALLIÉS joués par leur joueur (chantier
        // 3a, 2026-10-04) : un allié a ses deux créneaux, comme un héros —
        // sans quoi il ne jouerait plus jamais après son premier round.
        // `etat = 'captif'` est délibérément EXCLU : un captif non libéré
        // n'a pas de tour à ouvrir.
        GroupeMercenaire::where('groupe_id', $groupe->id)
            ->where('etat', 'actif')
            ->whereNotNull('position_x')
            // `deplacement_tire` : le dé de l'allié qui en lance un se relance au round suivant (`GroupeMercenaire::vitesse()`).
            ->update(['a_joue' => false, 'a_deplace' => false, 'a_agi' => false, 'deplacement_tire' => null]);

        // CAPTIFS PORTÉS (mode escorté, chantier « captifs-jetons »,
        // 2026-10-05) — REPRIS si leur porteur est tombé ce round, qu'il
        // vienne de tomber pendant SON tour (trap, terrain, tir ami — déjà
        // résolu avant que ce round ne se referme) ou pendant la phase des
        // monstres qui vient de finir ({@see self::reprendreCaptifsPortes()}
        // pour le détail de la règle et du point de passage). Les payloads
        // REMONTENT dans `$actions`, même geste que `ouvrirTourDesHeros()`
        // juste en dessous — un effet automatique que rien n'annonce est
        // injouable.
        foreach ($this->reprendreCaptifsPortes($groupe, $quete) as $repris) {
            $actions[] = $repris;
        }

        // Fin de round, APRÈS la phase des monstres : c'est le début du prochain
        // tour des héros. Les effets `prochain_tour` (Voile de Brume) expirent
        // donc ici — ils ont couvert la phase des monstres, ce qui est tout leur
        // intérêt.
        $this->sorts->expirerBuffsQuete($quete, DureeEffet::PROCHAIN_TOUR);

        // *Baguette d'Os* : « for one turn ». Le round se rouvre, les sbires
        // enrôlés redeviennent des monstres — et c'est le SEUL endroit qui les
        // libère : tant que `controle_par` tient, `phaseMonstres()` les saute.
        $this->libererSbiresControles($quete);

        // Puis le décompte des durées EXPRIMÉES EN TOURS (Empoisonné 3 tours…).
        $this->sorts->decrementerDurees($quete);

        // Même décompte, côté MONSTRES — stockage différent (JSON `habillage`
        // plutôt qu'un pivot avec colonne `duree`), donc une méthode à part,
        // mais appelée ICI et pour la MÊME raison : fin de round, après la
        // phase des monstres, avant que le tour suivant ne commence. Sans ça,
        // `terrifie`/`ralenti`/`paralyse` restaient posées à vie — trouvé en
        // relisant `jouerMonstre()`, dont le commentaire affirmait à tort que
        // `decrementerDurees()` s'en chargeait déjà (elle ne touche que
        // `personnage_conditions`, jamais `instances_monstres`).
        $this->sorts->decrementerDureesMonstres($quete);

        // Sorts des Sorciers de Morcar : « this turn only » (*Sharpen Blades*)
        // tombe à l'ouverture du round, et un bouclier dont le lanceur n'est plus
        // debout aussi. Annoncé dans `$actions` — un effet qui s'éteint sans un
        // mot est un effet muet.
        foreach ($this->dread->expirerBuffsDeRound($groupe, $quete) as $annonce) {
            $actions[] = $annonce;
        }

        // RELÈVEMENT STORY (Jungles of Delthrak, F9907 p. 5) : un héros à terre
        // gagne 1 point de Corps quand aucun monstre n'est actif et qu'un autre est
        // debout. AVANT le voile d'ombre et les ruptures : un héros relevé à l'ouverture
        // du round est debout pour ce round — il ne doit ni garder son voile ni
        // échapper à son tour, comme s'il n'était jamais tombé.
        foreach ($this->relevementsStory($groupe, $quete) as $relevement) {
            $actions[] = $relevement;
        }

        // MODE HEROIC (lot H1, F9907 p. 8) : à la place du relèvement Story, le JETON CRÂNE — un héros à terre le prend
        // au début de son tour suivant, et meurt s'il le commence avec. Avant le verdict de chute : une mort qui laisse
        // le groupe sans héros debout est un TPK, jugé plus bas.
        foreach (app(\App\Partie\Classique\MortHeroic::class)->cranes($groupe, $quete) as $crane) {
            $actions[] = $crane;
        }

        // VOILE D'OMBRE : « at the start of the spellcaster's turn, remove a
        // shadow token ». Un lanceur DEBOUT le voit tomber à l'ouverture de SON
        // tour (`MenuMoteur::deplacementDuTour()`) ; un lanceur TOMBÉ n'ouvre plus
        // de tour, et son voile ne doit pas durer jusqu'à la fin de la quête —
        // son jeton tombe donc ici, à l'ouverture du round. Remonte dans
        // `$actions` : un effet automatique que rien n'annonce est injouable.
        foreach (app(MoteurOmbre::class)->lanceursTombes($groupe, $quete) as $annonce) {
            $actions[] = $annonce;
        }

        // DÉBUT DU TOUR DES HÉROS — le seul qu'un moteur par rounds possède.
        // Deux règles des cartes de Dread s'y jouent, et nulle part ailleurs.
        //
        // ⚠ Les payloads REMONTENT dans `$actions` (par référence) : journalisés
        // en base, ils resteraient invisibles au fil du combat de la manette,
        // qui ne lit que le résultat de la requête. Un jet de dés que personne
        // ne voit n'a pas eu lieu pour la table — et c'est le jet qui décide si
        // le dormeur se réveille.
        foreach ($this->ouvrirTourDesHeros($groupe, $quete) as $ouverture) {
            $actions[] = $ouverture;
        }

        // ARÈNE (lot T2) : les jetons d'activation du Defender tombent avec le round.
        if ($groupe->estEnTournoi()) {
            $quete->instancesMonstres()->update(['active_ce_round' => false]);
        }

        Journal::ajouter($groupe, 'systeme', ['action' => 'nouveau_tour', 'quete_id' => $quete->id]);

        $verdict = $this->verdictDeChute($groupe, $quete);

        // ⚠ Pas de snapshot si tout le monde est au sol : un instantané « tout
        // le monde à terre » deviendrait faux dès que le joueur boit sa potion,
        // et c'est lui que `/reprise` rechargerait.
        // ARÈNE : aucun instantané — un combat d'arène se rejoue, il ne se reprend pas (`EtapesCampagne::SNAPSHOT`).
        if ($verdict === self::CHUTE_DEBOUT && ! $groupe->estArene()) {
            $this->sauvegarde->snapshotter($groupe->refresh(), Sauvegarde::ETIQUETTE_NOUVEAU_TOUR);
        }

        return $verdict;
    }

    /**
     * Verdict de chute du groupe : `debout`, `suspendu`, ou `tpk` — et dans ce
     * dernier cas la quête est close sur place.
     *
     * ⚠ Le cas `suspendu` est la raison d'être de cette méthode. Le coup qui
     * achevait le DERNIER héros debout concluait le round en `echouee` avant que
     * le joueur ait pu répondre à sa réaction : sa potion arrivait sur une quête
     * déjà perdue, et le moment le plus dramatique du jeu se jouait sans lui.
     * Tant qu'une offre CAPABLE de relever (`ACTIONS_RELEVANTES`) attend, on ne
     * tranche pas. Le verdict est repris à la résolution de l'offre — et, si le
     * téléphone ne répond jamais, à son expiration (`rattraperExpiration`).
     *
     * Idempotent : appelable autant de fois qu'on veut, il ne referme pas une
     * quête déjà close.
     *
     * ⚠ NE compte PLUS le MIND (René, 2026-10-01, qui revient sur l'arbitrage
     * du 2026-09-06 : « un héros à 0 Mind tombe »). 0 Mind met désormais en
     * ÉTAT DE CHOC (`Personnage::estEnChoc()`, *Against the Ogre Horde* p. 9),
     * pas à terre : `MoteurDegats::infligerMindAHeros()` ne pose plus
     * `tombe => true`. Cette méthode ne lit toujours QUE la colonne `tombe` —
     * elle n'a donc eu AUCUNE ligne à retirer pour suivre le changement, la
     * même discipline que `EtatPersonnageQuete::booted()` applique à la
     * narration de la chute, observée sur la colonne plutôt que câblée par
     * appelant. Conséquence assumée : un groupe entièrement EN CHOC (debout,
     * 1 dé d'attaque chacun) n'est plus un TPK — il reste `debout`, et doit se
     * sortir du pétrin en jouant, comme la carte le prévoit.
     */
    public function verdictDeChute(Groupe $groupe, Quete $quete): string
    {
        if ($quete->etat !== 'en_cours') {
            return self::CHUTE_TPK; // déjà tranché
        }

        // MODE STANDARD (lot K6) : un héros à terre qui ne s'est pas sauvé lui-même est mort — tranché AVANT le TPK.
        $this->annoncerMortsStandard($groupe, $quete);

        if ($quete->etatsPersonnages()->where('tombe', false)->exists()) {
            return self::CHUTE_DEBOUT;
        }

        $enAttente = $quete->etatsPersonnages()
            ->whereNotNull('reaction_en_attente')
            ->get()
            ->contains(fn (EtatPersonnageQuete $e) => in_array(
                (string) ($e->reaction_en_attente['action'] ?? ''),
                ReactionEffet::ACTIONS_RELEVANTES,
                true,
            ));

        if ($enAttente) {
            return self::CHUTE_SUSPENDUE;
        }

        // Tous les héros tombés → quête échouée, retour au hub : le groupe
        // vote recharger (POST reprise) ou abandonner (doc 05 §6) — les
        // snapshots de la quête sont CONSERVÉS pour la reprise.
        $this->echouerQuete($groupe, $quete);

        return self::CHUTE_TPK;
    }

    /**
     * Échoue la quête EN COURS : retour au hub, les snapshots sont
     * CONSERVÉS pour la reprise (doc 05 §6). Point de passage UNIQUE, qu'on
     * échoue sur un TPK ({@see self::verdictDeChute()}) ou sur la perte du
     * captif d'une mission « secourir » ({@see self::echouerSiCaptifPerdu()}) :
     * deux causes, une seule cérémonie de fin.
     *
     * ⚠ Les mercenaires RECRUTÉS ne sont plus consommés ici depuis le
     * chantier 1c (Wizards of Morcar, René 2026-10-06) : un TPK peut encore
     * être DÉFAIT par `POST /reprise` (le snapshot `debut_quete` les
     * restaure de toute façon), facturer leur entretien sur un échec qui va
     * être annulé le double-facturerait à la prochaine victoire. Seuls les
     * CAPTIFS scénarisés de cette quête (`mercenaire.captif`, jamais
     * recrutés) et les morts (`etat != 'actif'`) sont purgés — une
     * campagne abandonnée après ce TPK ne traîne pas un cadavre au hub.
     */
    private function echouerQuete(Groupe $groupe, Quete $quete, ?string $cause = null): void
    {
        $quete->update(['etat' => 'echouee']);

        // MODE ARÈNE (lot A6) : une défaite d'arène entre au palmarès (sans effet hors de l'arène).
        app(\App\Partie\Arene\PalmaresArene::class)->enregistrer($groupe, $quete, victoire: false);

        $payload = ['action' => 'quete_echouee', 'quete_id' => $quete->id];

        if ($cause !== null) {
            $payload['cause'] = $cause;
        }

        Journal::ajouter($groupe, 'systeme', $payload);

        // MODE HEROIC (lot H1) : tous les héros à terre, plus personne pour les soigner — ils meurent tous (« all four
        // heroes die », livret de règles de First Light). Puis les morts quittent le groupe.
        if ($groupe->estClassique()) {
            $morts = app(\App\Partie\Classique\MortHeroic::class);
            // Une charge abandonnée (lot K5k) n'est pas un TPK : les héros sont SORTIS, un compagnon resté à terre ne
            // meurt pas pour autant — la quête se rejoue, comme une sortie sans l'objet.
            if ($cause !== 'charge_abandonnee') {
                $morts->tousMorts($groupe, $quete);
            }
            $morts->retirerLesMorts($groupe);
        }

        $groupe->update(['phase' => 'hub', 'quete_courante_id' => null]);

        // Les alliés APPELÉS (Raptor du Fangwarden Armlet) ne survivent à aucune
        // quête, échouée ou non.
        app(AlliesInvoques::class)->purger($groupe);

        // OBJETS DE QUÊTE (F2 du plan restes, 2026-10-29) : la clé de laiton quitte le sac à la fin de la quête, échec compris.
        $this->equipement->purgerObjetsDeQuete($groupe);

        GroupeMercenaire::where('groupe_id', $groupe->id)
            ->where(function ($q) {
                $q->where('etat', '!=', 'actif')
                    ->orWhereHas('mercenaire', fn ($q2) => $q2->where('captif', true));
            })
            ->delete();
    }

    /**
     * Un héros en (hx,hy) est-il au contact de l'instance, en tenant compte de
     * l'emprise des grandes figurines (3.9) ? Le héros est au contact dès qu'il
     * jouxte N'IMPORTE QUELLE case de l'emprise.
     *
     * `$diagonale` élargit le voisinage de 4 à 8 cases pour les ARMES LONGUES
     * (Bâton, Épée longue). Le défaut `false` est ce qui rend l'asymétrie
     * canonique possible : les appels côté MONSTRE (riposte, tour de Zargon)
     * ne le passent jamais, donc un monstre ne frappe jamais en diagonale même
     * quand le héros, lui, le peut — le livret qualifie explicitement cette
     * case de « safe » (p. 14, cf. reference/16_armurerie.md §6.2).
     *
     * `MenuMoteur::monstreAuContact()` et celle-ci délèguent toutes deux à `InstanceMonstre::touche()` (2026-11-17).
     */
    private function heroAuContact(InstanceMonstre $instance, int $hx, int $hy, bool $diagonale = false): bool
    {
        // `InstanceMonstre::touche()` : l'emprise entière, et les murs en arêtes de SA carte (lot X1, 2026-11-17) — le
        // point de passage du menu aussi (`MenuMoteur::monstreAuContact()`) : les deux ne peuvent plus diverger.
        return $instance->touche($hx, $hy, $diagonale);
    }


    /**
     * GORE — les coups de corne que ce héros subit en FINISSANT son tour.
     *
     * « The 10 spaces surrounding it » : l'anneau de 10 cases n'existe que pour
     * une figure de DEUX cases (1×2) — 8 pour une seule, 12 pour 2×2 —, ce qui
     * est la raison pour laquelle le Minotaure est seedé `grande_taille 1×2`
     * (déduction écrite, pas lue : la carte ne dit pas la taille de la
     * figurine). Un Minotaure endormi, paralysé ou enchaîné ne frappe pas :
     * « may not gore if they are incapacitated ».
     *
     * @return list<array<string, mixed>>
     */
    private function coupsDeCorne(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat): array
    {
        if ($etat === null || $etat->tombe || $etat->position_x === null
            || $this->sorts->estInattaquable($personnage)) {
            return [];
        }

        $coups = [];
        $hx = (int) $etat->position_x;
        $hy = (int) $etat->position_y;

        foreach ($quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->whereNull('controle_par')->with('monstre')->orderBy('id')->get() as $minotaure) {
            if (! $minotaure->aCapacite('coup_de_corne') || $minotaure->position_x === null) {
                continue;
            }

            if ($this->sorts->monstreA($minotaure, MoteurSorts::MONSTRE_ENDORMI)
                || $this->sorts->monstreA($minotaure, MoteurSorts::MONSTRE_PARALYSE)
                || $this->sorts->monstreA($minotaure, MoteurSorts::MONSTRE_ENCHAINE)) {
                continue;
            }

            $e = $minotaure->monstre->emprise();
            $x0 = (int) $minotaure->position_x;
            $y0 = (int) $minotaure->position_y;
            $dedans = $hx >= $x0 && $hx < $x0 + $e['l'] && $hy >= $y0 && $hy < $y0 + $e['h'];
            $autour = $hx >= $x0 - 1 && $hx <= $x0 + $e['l'] && $hy >= $y0 - 1 && $hy <= $y0 + $e['h'];

            if ($dedans || ! $autour || (int) $personnage->fresh()->pv_body <= 0) {
                continue;
            }

            $nom = $minotaure->nomAffiche();
            $acteur = ['type' => 'monstre', 'id' => $minotaure->id, 'nom' => $nom];

            Journal::ajouter($groupe, 'action', [
                'type' => 'effet_dread',
                'texte' => "{$nom} encorne {$personnage->nom} qui finit son tour à son contact — Coup de corne",
                'ton' => 'degats',
                'mecanique' => 'coup_de_corne',
            ], $acteur);

            $coups[] = $this->resoudreAttaqueMonstre($groupe, $minotaure, $etat, 2, $acteur, $nom)
                + ['mecanique' => 'coup_de_corne'];
        }

        return $coups;
    }

    /**
     * Les ids à activer tout de suite d'après le résultat d'un monstre
     * (`activation_immediate`, posé par les sorts *Call Orcs*, *Call Goblins* et
     * *Orc Berserker*), qu'il soit seul ou rangé dans `actions_composites`.
     *
     * @param  array<string, mixed>  $resultat
     * @return list<int>
     */
    private function activationsImmediates(array $resultat): array
    {
        $ids = [];
        $plats = ($resultat['type'] ?? null) === 'actions_composites' ? (array) ($resultat['actions'] ?? []) : [$resultat];

        foreach ($plats as $action) {
            foreach ((array) ($action['activation_immediate'] ?? []) as $id) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * L'embuscade se déclenche : le coffre se révèle Dreadshifter, qui JOUE SON
     * TOUR TOUT DE SUITE (« it may move and attack immediately »). Le payload de
     * l'action jouée est rangé sous `action`, pour que la manette et le fil du
     * combat montrent le bond ET le coup dans le même geste.
     *
     * @return array<string, mixed>
     */
    private function declencherEmbuscade(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Personnage $declencheur): array
    {
        $revelation = app(MoteurEmbuscade::class)->reveler($groupe, $quete, $instance, $declencheur);

        $cibles = $this->ciblesDesMonstres($quete);

        if ($cibles->isNotEmpty()) {
            $revelation['action'] = $this->jouerMonstre($groupe, $quete, $instance->fresh()->load('monstre'), $cibles);
        }

        return $revelation;
    }

    /**
     * Le DREAD SKULL paraît et TIRE SUR LE COUP (« Immediately, and on Zargon's turn, the Dread
     * Skull makes a ranged attack »). Même patron que `declencherEmbuscade()` : la figure est
     * révélée, puis JOUE SON TOUR tout de suite — une tourelle ne fait que tirer, aucun
     * déplacement à rejouer. L'action jouée est rangée sous `action`, pour que le fil et la
     * table montrent l'apparition ET le tir dans le même geste.
     *
     * @return array<string, mixed>
     */
    private function declencherApparition(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Personnage $declencheur): array
    {
        $apparition = app(MoteurTourelle::class)->reveler($groupe, $instance, $declencheur);

        $cibles = $this->ciblesDesMonstres($quete);

        if ($cibles->isNotEmpty()) {
            $apparition['action'] = $this->jouerMonstre($groupe, $quete, $instance->fresh()->load('monstre'), $cibles);
        }

        return $apparition;
    }

    /**
     * Les figures cachées que les héros DEBOUT voient depuis où ils se tiennent, révélées et déjà
     * en train de tirer — pour tout ce qui change ce qu'un héros voit sans qu'il marche : une porte
     * qui s'ouvre, un levier, un sort. `$acteur` est le héros qui vient d'agir, crédité de
     * l'apparition quand c'est lui qui la voit.
     *
     * @return list<array<string, mixed>>
     */
    private function apparitionsDesHerosDebout(Groupe $groupe, Quete $quete, Personnage $acteur): array
    {
        $etats = $quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->with('personnage')->get();

        // L'acteur d'abord : c'est lui que la figure a vu en premier quand ils la voient tous.
        $etats = $etats->sortBy(fn (EtatPersonnageQuete $e) => $e->personnage_id === $acteur->id ? 0 : 1)->values();

        $cases = $etats->map(fn (EtatPersonnageQuete $e) => [
            'x' => (int) $e->position_x, 'y' => (int) $e->position_y, 'personnage_id' => (int) $e->personnage_id,
        ])->all();

        $payloads = [];

        foreach (app(MoteurTourelle::class)->apparitionsEnVue($quete, $cases) as $vue) {
            $declencheur = $etats->firstWhere('personnage_id', $vue['personnage_id'])?->personnage ?? $acteur;
            $payloads[] = $this->declencherApparition($groupe, $quete, $vue['instance'], $declencheur);
        }

        return $payloads;
    }

    /**
     * Les trajets d'un tour de Dread — les jambes de Draconic Flight (`deplacement_monstre`, `vol: true`) —
     * rejoignent `mouvementsAnime` : la table les fait marcher case par case, comme toute marche de monstre.
     *
     * ⚠ Sans cela, le Dragon se téléportait sur la table : `MoteurDread` écrit la position en base, mais le
     * trajet n'était enregistré ici par personne (2026-10-16). Un test en jeu le verrouille
     * (`DragonFirstLightTest`, diffusion de l'état).
     *
     * @param  array<string, mixed>  $action
     */
    private function animerTrajetsDread(array $action): void
    {
        $actions = ($action['type'] ?? null) === 'actions_composites' ? (array) $action['actions'] : [$action];

        foreach ($actions as $a) {
            if (is_array($a) && ($a['type'] ?? null) === 'deplacement_monstre' && ! empty($a['vol']) && ! empty($a['chemin'])) {
                $this->mouvementsAnime[] = [
                    'type' => 'monstre',
                    'id' => (int) $a['id'],
                    'depart' => $a['depart'],
                    'chemin' => $a['chemin'],
                ];
            }
        }
    }

    /**
     * Script C2 d'un monstre : pour les boss/sous-boss, MoteurDread gère la
     * régénération, les sorts de Dread et la Charge en priorité. Pour les
     * monstres de base (et en repli pour les boss sans action Dread), comportement
     * classique : approche du héros le plus proche puis attaque si adjacent —
     * avec Frappe de zone si capacité et plusieurs héros adjacents.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return array<string, mixed>
     */
    /**
     * LES HÉROS QU'UN MONSTRE PEUT VISER — point de passage unique de la phase des monstres, de leur révélation et de
     * leur apparition (six copies de la même requête jusqu'au 2026-11-16) : debout, sur le plateau, et pas cachés
     * (Voile de Brume : un héros « inattaquable » est ignoré du ciblage jusqu'à son prochain tour).
     *
     * « Sur le plateau » : un héros qui attend HORS DU PLATEAU devant la porte d'entrée (mode classique, René
     * 2026-11-16) n'a pas de case — lu `(int) null`, il était en (0, 0), et un gobelin voisin de ce coin le frappait.
     *
     * @return Collection<int, EtatPersonnageQuete>
     */
    private function ciblesDesMonstres(Quete $quete): Collection
    {
        return $quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->with('personnage')->get()
            ->reject(fn (EtatPersonnageQuete $c) => $this->sorts->estInattaquable($c->personnage))
            ->values();
    }

    private function jouerMonstre(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles): array
    {
        // « IGNORES DISGUISED HEROES » (mode classique, lot E2 — F6646 q. 2 B, C) : un héros déguisé n'est pas une cible
        // pour cette figure (capacité de profil `ignore_deguises`).
        if ($instance->aCapacite('ignore_deguises')) {
            $cibles = $cibles->reject(fn (EtatPersonnageQuete $c) => (bool) $c->deguise)->values();
        }
        $nomMonstre = $instance->nomAffiche();
        $acteur = ['type' => 'monstre', 'id' => $instance->id, 'nom' => $nomMonstre];

        // Sommeil (doc 02 §7) : le monstre endormi NE JOUE PAS tant qu'il
        // n'est pas attaqué — une attaque le réveille (resoudreAttaque /
        // sortDegats retirent la condition).
        $reveil = null;

        if ($this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENDORMI)) {
            // « or on a future turn by a monster rolling 1 red die for each of
            // its Mind Points. If a 6 is rolled, the spell is broken. » La
            // tentative a lieu AU DÉBUT de son tour : s'il se réveille, il joue
            // ce tour-ci — le dormeur qui se réveille n'a pas à perdre en plus
            // le tour qu'il vient de regagner.
            $rupture = $this->sorts->tenterRuptureSommeil($instance);

            if (! $rupture['rompu']) {
                $payload = [
                    'type' => 'monstre_endormi', 'monstre' => $nomMonstre, 'action' => 'endormi',
                    'des_rupture' => $rupture['faces'],
                ];
                Journal::ajouter($groupe, 'action', $payload, $acteur);

                return $payload;
            }

            $reveil = [
                'type' => 'monstre_reveille', 'monstre' => $nomMonstre,
                'des_rupture' => $rupture['faces'],
            ];
            Journal::ajouter($groupe, 'action', $reveil, $acteur);
        }

        $xAvant = $instance->position_x;
        $yAvant = $instance->position_y;
        // PORTE ASSIÉGÉE (mode classique, lot E2, F6646 q. 8 F) : posté à son contact, sans héros à portée, il la frappe.
        $assaut = $this->dormants->estDormant($instance) ? null
            : app(\App\Partie\Classique\PortesSpeciales::class)->assaut($groupe, $quete, $instance, $cibles);
        if ($assaut !== null) {
            Journal::ajouter($groupe, 'action', $assaut, $acteur);
            $action = $assaut;
        } else {
            $action = $this->jouerMonstreEveille($groupe, $quete, $instance, $cibles, $nomMonstre, $acteur);
            $action = $this->gestesPassifs($groupe, $quete, $instance, $cibles, $action, $acteur, $nomMonstre, $xAvant, $yAvant);
        }

        // ⚠ Le réveil était JOURNALISÉ MAIS JAMAIS RETOURNÉ : le dormeur rouvrait les
        // yeux, jouait son tour, et le fil ne disait que le tour. Le réveil précède
        // son action dans le MÊME résultat (`actions_composites`, étalé par
        // `phaseMonstres()`), donc il se lit dans l'ordre où il s'est produit.
        if ($reveil === null) {
            return $action;
        }

        return [
            'type' => 'actions_composites',
            'monstre' => $nomMonstre,
            'actions' => [$reveil, ...(($action['type'] ?? null) === 'actions_composites' ? (array) $action['actions'] : [$action])],
        ];
    }

    /**
     * Ce que la figure a FAIT ce tour-ci, lu sur le résultat : un déplacement ou une frappe lève l'intouchabilité
     * d'un passif (`MoteurDormants::marquerGeste()`) ; l'attaque de l'ESPRIT (`attaque_mind`) se joue après le reste du
     * tour — chaque tour pour Borokk, seulement après une frappe pour Bellthor. Un sommeil, une paralysie, une
     * tempête, une fumée, une étreinte ou une ombre ne laissent pas la figure agir : pas d'esprit non plus.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function gestesPassifs(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles, array $action, array $acteur, string $nomMonstre, mixed $xAvant, mixed $yAvant): array
    {
        // Le monstre ordinaire, sans passif ni attaque de l'esprit, ne paie ni relecture ni lecture : rien à lire.
        if ($this->dormants->declencheur($instance) === null && ! $instance->aCapacite('attaque_mind')) {
            return $action;
        }

        $types = $this->typesDuTour($action);
        $frappe = $this->frappeDeHeros($action);

        $apres = $instance->fresh();

        if ($apres === null || $apres->etat !== 'actif') {
            return $action;
        }

        if ($apres->position_x !== $xAvant || $apres->position_y !== $yAvant) {
            $this->dormants->marquerGeste($apres, false);
        }

        if ($frappe) {
            $this->dormants->marquerGeste($apres, true);
        }

        $bloque = array_intersect($types, ['monstre_saute_tour', 'monstre_paralyse', 'monstre_enfume', 'monstre_endormi',
            'monstre_enchaine', 'etreinte_maintenue', 'monstre_dans_l_ombre']) !== [];
        $param = $apres->capaciteParametree('attaque_mind');

        if ($bloque || ! is_array($param) || (($param['apres_attaque'] ?? false) && ! $frappe)) {
            return $action;
        }

        $mind = $this->attaqueMindMonstre($groupe, $quete, $apres, $cibles, $acteur, $nomMonstre);

        if ($mind === null) {
            return $action;
        }

        return [
            'type' => 'actions_composites',
            'monstre' => $nomMonstre,
            'actions' => [...(($action['type'] ?? null) === 'actions_composites' ? (array) $action['actions'] : [$action]), $mind],
        ];
    }

    /**
     * Une frappe ATTEINT-elle un héros ? Une attaque de corps, une frappe de zone ou une charge — mais pas une attaque
     * portée à un allié : « moves or attacks a hero » (la statue) ne se lit que sur les héros. Récursif sur les composites.
     */
    private function frappeDeHeros(array $action): bool
    {
        if (($action['type'] ?? null) === 'actions_composites') {
            foreach ((array) ($action['actions'] ?? []) as $sous) {
                if ($this->frappeDeHeros((array) $sous)) {
                    return true;
                }
            }

            return false;
        }

        if (! in_array($action['type'] ?? null, ['attaque_monstre', 'frappe_de_zone', 'charge'], true)) {
            return false;
        }

        return ($action['cible']['type'] ?? 'heros') !== 'allie';
    }

    /** Les types de toutes les actions d'un tour, composites étalés. @return list<string> */
    private function typesDuTour(array $action): array
    {
        $types = [(string) ($action['type'] ?? '')];

        foreach (($action['type'] ?? null) === 'actions_composites' ? (array) ($action['actions'] ?? []) : [] as $sous) {
            $types = [...$types, ...$this->typesDuTour((array) $sous)];
        }

        return $types;
    }

    /**
     * ATTAQUE DE L'ESPRIT (`attaque_mind` : Borokk, Kellar's Keep q. 9 ; Bellthor, Witch Lord q. 5). La figure lance
     * ses dés de combat contre le Mind d'UN héros à portée et en vue — « in the same room or corridor and in his line
     * of sight » (salle ou couloir pour Borokk, salle seulement pour Bellthor) — et chaque crâne retire 1 Mind
     * (`MoteurDegats::infligerMindAHeros()`, le seul producteur). Le héros visé est le plus faible en Mind (ordre de
     * lecture pour départager), comme le choix de la tourelle. À 0 Mind le héros entre en état de CHOC, pas en mort
     * (Q1, `Personnage::estEnChoc()`) : c'est l'arbitrage du 2026-10-01 que cette boîte plus ancienne suit.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    private function attaqueMindMonstre(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles, array $acteur, string $nomMonstre): ?array
    {
        $param = $instance->capaciteParametree('attaque_mind');

        if (! is_array($param)) {
            return null;
        }

        $dormants = $this->dormants;
        $salle = $dormants->salleDe($quete, $instance);
        $zone = collect(app(MoteurDread::class)->casesDeSalleOuCouloir($quete, $instance))
            ->map(fn (array $c) => "{$c['x']},{$c['y']}")->flip();
        $grille = FabriqueGrille::pour($quete);

        $eligibles = $cibles->filter(function (EtatPersonnageQuete $c) use ($param, $salle, $zone, $dormants, $quete, $instance, $grille) {
            $dansLaPortee = ($param['portee'] ?? null) === 'salle'
                ? $salle !== null && $dormants->salleDeHeros($quete, $c) === $salle
                : $zone->has("{$c->position_x},{$c->position_y}");

            return $dansLaPortee && $grille->ligneDeVue(
                (int) $instance->position_x, (int) $instance->position_y,
                (int) $c->position_x, (int) $c->position_y, figuresBloquent: true,
            );
        })->values();

        $cible = $eligibles
            ->sortBy(fn (EtatPersonnageQuete $c) => (int) $c->personnage->pv_mind * 1000000 + (int) $c->id)
            ->first();

        if ($cible === null) {
            return null;
        }

        $faces = [];
        $cranes = 0;

        for ($i = 0; $i < (int) $param['des']; $i++) {
            $face = $this->des->deCombat();
            $faces[] = $face->value;

            if ($face === FaceDeCombat::Crane) {
                $cranes++;
            }
        }

        $heros = $cible->personnage;
        $perdus = $this->degats->infligerMindAHeros($heros, $cranes, MoteurDegats::SOURCE_ATTAQUE_MIND_MONSTRE);
        $heros = $heros->fresh();

        $payload = [
            'type' => 'attaque_mind_monstre',
            'monstre' => $nomMonstre,
            'cible' => ['id' => (int) $cible->id, 'nom' => $heros->nom, 'personnage_id' => (int) $heros->id],
            'des' => $faces,
            'cranes' => $cranes,
            'perdus' => $perdus,
            'choc' => $heros->estEnChoc(),
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Le tour d'un monstre ÉVEILLÉ — tout ce qui suit le contrôle du Sommeil.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function jouerMonstreEveille(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles, string $nomMonstre, array $acteur): array
    {
        if ($quete->estConstruite()) {
            if ($instance->deplacementEffectif() === 0 && (int) data_get($instance->habillage, 'profil_quete.attaque', 1) === 0) {
                return ['monstre' => $nomMonstre, 'action' => 'immobile'];
            }
            $pacifies = (array) data_get($quete->documentConstruit(), 'regles.monstres_pacifies_par_drapeau', []);
            $slugBase = \App\Partie\Classique\CatalogueConstructeur::slug((string) ($instance->monstre?->nom_base ?? ''));
            if (isset($pacifies[$slugBase]) && $quete->aDrapeau((string) $pacifies[$slugBase])) {
                return ['monstre' => $nomMonstre, 'action' => 'immobile'];
            }
        }

        // Tempête : « un monstre choisi PASSE SON PROCHAIN TOUR » (Kellar's Keep
        // p. 15). Le tour entier saute — ni déplacement ni attaque —, et la
        // condition est consommée à cette activation-ci. On ne bloquait
        // auparavant que l'attaque, en laissant le monstre avancer librement :
        // il refermait la distance, et le sort ne faisait que retarder d'un tour
        // un coup qu'il portait ensuite au contact.
        if ($this->sorts->monstreA($instance, MoteurSorts::MONSTRE_SAUTE_TOUR)) {
            $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_SAUTE_TOUR);

            $payload = ['type' => 'monstre_saute_tour', 'monstre' => $nomMonstre, 'action' => 'saute_tour'];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // BOMBE FUMIGÈNE : « until that monster's next turn ». Ce tour-ci EST
        // son prochain tour — la fumée se dissipe donc en s'y activant, comme
        // la tempête juste au-dessus, et la créature ne fait rien pendant qu'on
        // lui reprend sa case. Elle réoccupe le terrain dès la ligne suivante.
        if ($this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENFUME)) {
            $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_ENFUME);

            $payload = ['type' => 'monstre_enfume', 'monstre' => $nomMonstre, 'action' => 'enfume'];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // Paralysé (Flamme hypnotique) : « unable to move, attack, or defend »
        // pendant 3 tours. ⚠ La condition n'est PAS consommée ici, contrairement
        // à la tempête : elle dure, et c'est `MoteurSorts::decrementerDureesMonstres()`
        // qui la retire (fin de round, `ouvrirNouveauTour()`) — PAS
        // `decrementerDurees()`, qui ne touche que `personnage_conditions`
        // (héros) et ignore tout ce qui vit dans `instances_monstres.habillage`.
        // Ce commentaire disait le contraire jusqu'au 2026-08-24 : la condition
        // n'était donc en réalité JAMAIS retirée, un monstre paralysé restait
        // paralysé pour le reste de la quête.
        if ($this->sorts->monstreA($instance, MoteurSorts::MONSTRE_PARALYSE)) {
            $payload = ['type' => 'monstre_paralyse', 'monstre' => $nomMonstre, 'action' => 'paralyse'];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // Étreinte du Yéti (doc 18 §2) : « le Yéti ne peut alors faire aucune
        // autre attaque » tant qu'il tient un héros — il resserre, il n'avance
        // ni ne frappe. Le saignement automatique lui-même est porté par la
        // condition de la VICTIME (`saignerParConditions()`, à son propre
        // rythme de tour) ; ce contrôle n'a qu'un rôle, faire taire l'attaque
        // du Yéti tant que la prise dure. Dérivé de la condition et non d'un
        // état propre au monstre — voir `MoteurDread::victimeDeLetreinte()`.
        $etreint = $this->dread->victimeDeLetreinte($instance);

        if ($etreint !== null) {
            $victime = $cibles->firstWhere('personnage_id', $etreint)
                ?? $quete->etatsPersonnages()->where('personnage_id', $etreint)->first();

            $payload = [
                'type' => 'etreinte_maintenue',
                'monstre' => $nomMonstre,
                'cible' => ['personnage_id' => $etreint, 'nom' => $victime?->personnage?->nom],
                'action' => 'etreinte',
            ];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // Boss / sous-boss : sorts de Dread + capacités spéciales (Régénération,
        // Charge). Si une action Dread a été jouée, on retourne son payload.
        $tier = $instance->monstre->tier ?? 'base';

        // GOLEM : *Breath of the Construct* — « once as an action » (F9907 p. 23). Une ACTION, donc
        // elle remplace le reste du tour du Golem ; lue ici, avant les sorts, comme n'importe quelle
        // capacité de boss qui consomme l'action (`AdversairesDelthrak::souffle()`).
        $souffle = app(AdversairesDelthrak::class)->souffle($groupe, $quete, $instance, $cibles, $acteur);

        if ($souffle !== null) {
            return $souffle;
        }

        // UNE FIGURE IMMOBILE QUI A QUELQU'UN À PORTÉE FRAPPE avant de lancer quoi que ce soit : le
        // Bloomrot Scion « has a sweeping attack that targets all heroes adjacent and diagonal to
        // it » (5 dés sur chacun) et « may cast Channel Dread at will » — la magie à volonté est son
        // arme quand personne n'est à sa portée, pas ce qu'il choisit contre un héros collé à lui.
        $herosAPortee = $instance->monstre->estImmobile()
            && $cibles->contains(fn (EtatPersonnageQuete $c) => $this->heroAuContact(
                $instance, (int) $c->position_x, (int) $c->position_y,
                $this->dread->aCapacite($instance, 'attaque_diagonale'),
            ));

        // ⚠ Le tier ne suffit PLUS à décider qui lance un sort : les extensions donnent la magie à des
        // créatures de tier `base` (le Cultiste du Dread, le Spectre, et Nexrael, l'apprenti sorcier
        // d'*Against the Ogre Horde* p. 31 — « can cast Mind Burst »). Tant que seuls les sous-boss et les
        // boss appelaient `jouerTourDread()`, un lanceur de tier `base` avait un répertoire, un archétype,
        // des usages réarmés à chaque quête… et ne lançait JAMAIS rien. Un répertoire non vide ouvre la porte.
        if ((in_array($tier, ['sous_boss', 'boss'], true) || $this->dread->aUnRepertoire($instance)) && ! $herosAPortee) {
            $positionAvant = ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y];
            $actionDread = $this->dread->jouerTourDread($groupe, $quete, $instance, $cibles);

            if ($actionDread !== null) {
                $this->animerTrajetsDread($actionDread);

                // Un sorcier qui vient de lancer peut encore MARCHER, jamais frapper (`avancerApresSortDread()`).
                return $this->avancerApresSortDread($groupe, $quete, $instance, $cibles, $actionDread, $positionAvant, $nomMonstre, $acteur);
            }
        }

        // ENCHAÎNÉ (*Chains of Darkness*, Spells of Darkness, 2026-10-06) :
        // « may not move or attack […]. They may defend or cast spells. »
        // Vérifiée APRÈS la tentative de sort de Dread ci-dessus, jamais
        // avant : un Sorcier enchaîné qui lance encore un sort ce tour-là
        // tient sa carte au pied de la lettre — seul ce qui suit (déplacement,
        // approche, attaque au contact) est encore à bloquer. Consommée à
        // cette activation, sans compteur — même famille que `saute_tour`/
        // `enfume` juste au-dessus, qui n'en portent pas non plus.
        if ($this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENCHAINE)) {
            $this->sorts->retirerConditionMonstre($instance, MoteurSorts::MONSTRE_ENCHAINE);

            $payload = ['type' => 'monstre_enchaine', 'monstre' => $nomMonstre, 'action' => 'enchaine'];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // ⚠ `franchitAllies` : un monstre franchit un AUTRE MONSTRE. Décision de
        // NOUS — aucun livret ne l'écrit (René, 2026-09-04) —, retenue par
        // symétrie avec les héros et pour une raison pratique : sans elle, une
        // file de créatures dans un couloir se paralyse elle-même, celle de tête
        // bloquant toutes les suivantes. Traverser n'est pas s'arrêter :
        // `derniereCaseOuSArreter()` recule jusqu'à une case réellement libre.
        $grille = $this->grille($quete, exceptInstanceId: $instance->id, franchitAllies: true);

        // Monstre à distance (3.4) : s'il a une ligne de vue sur un héros, il TIRE
        // plutôt que de foncer au contact (au contact, il frappe en corps-à-corps,
        // un dé de moins). Sans cible en vue, il retombe sur l'approche standard
        // ci-dessous (pour gagner une ligne de tir au tour suivant).
        //
        // TIR AU CHOIX (Gruulob, « they may choose to fire at range at any hero in
        // their line of sight », `Monstre::aTirAuChoix()`) : un monstre de mêlée qui
        // voit un héros tire SUR PLACE, avec ses dés d'attaque ordinaires, et ne
        // recule jamais — c'est le trait de l'archer, pas celui-ci. Dès qu'une figure
        // est à son contact, il frappe comme tout monstre (le choix reste « tirer »,
        // jamais une option que l'IA trancherait).
        $tirAuChoix = $instance->monstre->aTirAuChoix()
            && ! $this->figureAuContact($instance, $cibles, $quete);

        // TOURELLE (`App\Engine\MotsClesAdversaires`, René 2026-10-15 : un seul mécanisme pour le
        // Guardian Effigy et le Dread Skull) : immobile, elle fait feu à chaque tour sur un héros
        // en ligne de vue — AU CONTACT COMME À DISTANCE, aux mêmes dés (« any one hero in its line
        // of sight »), et jamais ne recule ni n'avance : le repli est le trait de l'archer.
        $tourelle = $instance->monstre->estTourelle();

        if ($instance->monstre->aDistance() || $tirAuChoix || $tourelle) {
            // Il se REPLACE d'abord (René, 2026-08-23) : un archer collé frappait
            // au corps-à-corps sans jamais décrocher — 1 dé au lieu de 4 pour
            // l'Archer elfe, dont la fiche « Attack 4 (1 if adjacent) » dit
            // exactement l'inverse. Et sans ligne de mire, il fonçait au contact
            // comme un corps-à-corps, se privant lui-même de son arme. Le tir au
            // choix ne recule pas : seul l'archer se replace.
            $repli = null;

            if ($instance->monstre->aDistance()) {
                $repli = $this->replacerTireur($groupe, $quete, $instance, $cibles, $grille, $acteur, $nomMonstre);

                if ($repli !== null) {
                    $grille = $this->grille($quete, exceptInstanceId: $instance->id, franchitAllies: true);
                }
            }

            $tir = $this->tirerSiCibleEnVue($groupe, $quete, $instance, $cibles, $grille, $acteur, $nomMonstre, tourelle: $tourelle);

            // UNE ACTIVATION PUBLIE TOUT CE QU'ELLE A FAIT (contrat « L'activation alternée », 2026-11-12, validation par
            // combats d'agents) : le repli d'abord, puis le tir. Le `repli_tireur` est déjà journalisé par
            // `replacerTireur()` — il n'est pas journalisé une seconde fois ici.
            if ($tir !== null) {
                return $repli === null ? $tir : $this->actionsEnchainees($repli, $tir);
            }

            // Un repli rend TOUJOURS une ligne de tir : `replacerTireur()` ne choisit qu'une case qu'un héros voit, et
            // `tirerSiCibleEnVue()` le voit aussi. Ce retour ne devrait jamais servir ; s'il sert, le repli reste
            // l'activation entière — publié et journalisé — plutôt qu'une marche masquée derrière lui.
            if ($repli !== null) {
                return $repli;
            }
        }

        // Éthéré : murs, portes, mobilier et figures s'effacent. Agile : le
        // mobilier et les figures seulement. Les deux interdits que la grille ne
        // sait pas porter — ne pas finir sur une case occupée, ne pas entrer
        // dans une zone non découverte — sont tenus juste après, au moment de
        // choisir la case d'arrivée.
        $this->appliquerModeDeMarche($grille, $instance);

        // Attaque en DIAGONALE (Assassin, Rise of the Dread Moon — carte
        // scannée, reference/20_cartes_monstres.md : « Each Assassin may
        // attack diagonally. ») : le mot-clé `attaque_diagonale` avait déjà
        // deux lecteurs — les armes longues (`effet['attaque_diagonale']`,
        // `ResolveurTour::frapper()`) et les mercenaires (`merc->capacites`,
        // `resoudreAttaqueDAllie()`) — jamais un monstre. Troisième lecteur,
        // MÊME mot-clé, pas une copie de la règle : calculé UNE FOIS ici et
        // réinjecté à chaque appel de `heroAuContact()` qui décide de
        // l'adjacence d'attaque de CETTE instance, plus bas dans cette même
        // méthode. ⚠ Ne couvre QUE cette méthode : aucun monstre sourcé ne
        // cumule aujourd'hui `attaque_diagonale` avec `portee: distance`
        // (`tirerSiCibleEnVue()`) ni avec `deux_attaques` (`deuxAttaques()`,
        // qui cherche sa SECONDE cible dans une méthode séparée) — les deux
        // restent donc sur l'ancien contact orthogonal, nommé plutôt que
        // deviné plutôt que de faire voyager ce booléen sans besoin réel.
        $diagonalesMonstre = $this->dread->aCapacite($instance, 'attaque_diagonale');

        // Le rejeton s'accroche plutôt que de frapper : sa fiche porte Attaque 0,
        // sa menace est le jeton qu'il dépose sur la fiche du héros.
        $accroche = $this->dread->accrocher($groupe, $instance, $cibles, $acteur);

        if ($accroche !== null) {
            return $accroche;
        }

        // Le Gremlin des glaces vole plutôt que de frapper (doc 18 §2) — même
        // famille de retour anticipé : « attacks OR steals ». Tant qu'il porte
        // un butin, cette même activation ne fait que contrôler la ligne de
        // vue (voir `MoteurDread::voler()`) avant de laisser le tour se jouer
        // normalement.
        $vol = $this->dread->voler($groupe, $quete, $instance, $cibles, $acteur);

        if ($vol !== null) {
            return $vol;
        }

        // Figure la plus proche — HÉROS OU ALLIÉ (René, 2026-10-04 : « Corrige
        // le fait que les ennemis n'attaquent pas les alliés ») : plus court
        // chemin vers une case adjacente (sa propre case si déjà au contact).
        // Les héros d'abord, puis les alliés : à distance ÉGALE, le héros reste
        // la cible — seul un allié strictement plus proche détourne le monstre.
        // C'est le comportement d'avant pour tout groupe sans allié.
        $meilleure = $this->cibleLaPlusProche($quete, $instance, $cibles, $grille, $diagonalesMonstre);

        // LE LABYRINTHE (mode classique, lot E2 — Morcar q. 7 : « Monsters who travel the Labyrinth may emerge into any
        // discovered area without rolling ») : hors de portée par le chemin normal, il emprunte un tunnel et ressort au
        // contact d'un héros ; la cible se relit de là.
        if ($quete->estConstruite()
            && (app(\App\Partie\Classique\Labyrinthe::class)->voyageDuMonstre($groupe, $quete, $instance, $grille, $meilleure) !== null
                // LES PORTAILS (lot E2, First Light q. 2 : « Monsters may move through portals to any other portal already used by heroes »).
                || app(\App\Partie\Classique\Portails::class)->voyageDuMonstre($groupe, $quete, $instance, $grille, $meilleure) !== null)) {
            $instance->refresh();
            $grille = $this->grille($quete, exceptInstanceId: $instance->id, franchitAllies: true);
            $meilleure = $this->cibleLaPlusProche($quete, $instance, $cibles, $grille, $diagonalesMonstre);
        }

        if ($meilleure === null) {
            // Spawn : ceinturé de personne, il pond. « En alternative à chaque
            // tour » — c'est l'action de ce tour, il n'attaquera pas.
            $ponte = $this->dread->pondre($groupe, $quete, $instance, $acteur);

            return $ponte ?? ['monstre' => $nomMonstre, 'action' => 'immobile'];
        }

        [$cible, $chemin] = $meilleure;

        // Spawn : hors contact, pondre vaut mieux qu'avancer d'un pas — la
        // carte en fait une alternative au tour, pas un bonus.
        if ($chemin !== [] && ($ponte = $this->dread->pondre($groupe, $quete, $instance, $acteur)) !== null) {
            return $ponte;
        }

        // Se rapprocher : la marche (trajet, pas, case d'arrêt, trace pour la table) est `marcheVersLaCible()`.
        $marche = $this->marcheVersLaCible($groupe, $quete, $instance, $grille, $chemin, $nomMonstre, $acteur);
        $adjacent = $this->heroAuContact($instance, (int) $cible->position_x, (int) $cible->position_y, $diagonalesMonstre);

        // UNE ACTIVATION PUBLIE TOUT CE QU'ELLE A FAIT (contrat « L'activation alternée », 2026-11-12, validation par combats
        // d'agents) : la marche est journalisée ICI, une fois, puis rendue AVANT ce qui suit (`enchainerMarche()`). Une marche
        // VIDE — figure déjà au contact — ne s'est pas faite : rien à dire. Une figure qui n'avance pas et n'est pas au
        // contact le dit toujours (« ne peut pas avancer »), comme avant.
        if ($marche['chemin'] !== [] || ! $adjacent) {
            Journal::ajouter($groupe, 'action', $marche['deplacement'], $acteur);
        }

        // BRASIER (« Any creature who moves through the bonfire… », Jungles of
        // Delthrak p. 4) : le monstre brûle comme le héros, sur le chemin qu'il
        // vient RÉELLEMENT de parcourir. ⚠ Un monstre qui meurt en marchant ne
        // frappe pas : on rend la marche puis le compte rendu de sa brûlure, pour issue du tour.
        if ($marche['brulure'] !== null && $marche['brulure']['vaincu']) {
            return $this->enchainerMarche($marche, $marche['brulure']);
        }

        // TRAPPE DE TÉLÉPORTATION : le monstre vient d'être porté sur la jumelle, son tour
        // s'achève là — « the hero's or monster's turn is over » (F7539 p. 15). Pas de frappe.
        if ($marche['teleportation'] !== null) {
            return $marche['deplacement'];
        }

        // VOILE D'OMBRE (*Cloak of Shadows*) : « heroes and monsters on the tile
        // may not attack ». Le monstre qui se tient sous le voile a pu marcher
        // jusqu'au contact — il n'a pas pu le faire sous l'ombre ailleurs, la
        // carte ne l'interdit pas —, mais il ne frappe pas : ni coup simple, ni
        // frappe de zone, ni double attaque, ni coup sur un allié, qui passent
        // tous APRÈS ce point. Le tir à distance est déjà fermé par la ligne de
        // vue (`Grille::ligneDeVue()`). Annoncé : un monstre qui reste les bras
        // ballants sans qu'on sache pourquoi est un effet automatique muet.
        if ($adjacent && app(MoteurOmbre::class)->contientMonstre($quete, $instance)) {
            $payload = [
                'type' => 'monstre_dans_l_ombre',
                'monstre' => $nomMonstre,
                'action' => 'ombre',
                'id' => $instance->id,
            ];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $this->enchainerMarche($marche, $payload);
        }

        if (! $adjacent) {
            return $marche['deplacement'];
        }

        // La cible est un ALLIÉ : attaque simple, sa propre défense. Les
        // capacités ci-dessous (frappe de zone, choix tactique) raisonnent sur
        // des HÉROS et le restent — limite nommée, docs/regles/combat-et-tour.md.
        if ($cible instanceof GroupeMercenaire) {
            return $this->enchainerMarche($marche, $this->resoudreAttaqueMonstreSurAllie(
                $groupe, $quete, $instance, $cible, $instance->attaqueEffective(), $acteur, $nomMonstre,
            ));
        }

        // Frappe de zone (capacité) : si plusieurs héros adjacents, tous sont touchés.
        if ($this->dread->aCapacite($instance, 'frappe_de_zone')) {
            $adjacents = $cibles->filter(fn (EtatPersonnageQuete $c) => $this->heroAuContact($instance, (int) $c->position_x, (int) $c->position_y, $diagonalesMonstre)
            )->values();

            if ($adjacents->count() >= 2) {
                return $this->enchainerMarche($marche, $this->dread->frappeDeZone($groupe, $instance, $cibles, $acteur, $adjacents));
            }
        }

        // Deux attaques par tour (Ours polaire de guerre, Frozen Horror p. 37) —
        // décision 100 % mécanique (jamais LLM).
        if ($this->dread->aCapacite($instance, 'deux_attaques')) {
            return $this->enchainerMarche($marche, $this->deuxAttaques($groupe, $instance, $cible, $cibles, $acteur, $nomMonstre));
        }

        // Attaque simple du héros adjacent — moteur seul.
        return $this->enchainerMarche($marche, $this->resoudreAttaqueMonstre(
            $groupe, $instance, $cible, $instance->attaqueEffective(), $acteur, $nomMonstre,
        ));
    }

    /**
     * La marche d'une activation, rendue AVANT ce qui la suit dans le même tour (contrat « Une activation de monstre publie
     * TOUT ce qu'elle a fait », 2026-11-12). La marche a déjà été journalisée par l'appelant : ici on ne fait que la publier.
     * Une marche VIDE ne se publie pas — `$suite` seul. Un seul niveau d'étalement : `actionsEnchainees()` aplatit les deux
     * côtés, la phase des monstres ne défaisant qu'un niveau de composite.
     *
     * @param  array<string, mixed>  $marche  `marcheVersLaCible()`
     * @param  array<string, mixed>  $suite
     * @return array<string, mixed>
     */
    private function enchainerMarche(array $marche, array $suite): array
    {
        if ($marche['chemin'] === []) {
            return $suite;
        }

        return $this->actionsEnchainees($marche['deplacement'], $suite);
    }

    /**
     * La figure la plus proche qu'un monstre peut rejoindre ou frapper : HÉROS OU ALLIÉ (René, 2026-10-04), à
     * distance égale le héros. Rend `[cible, chemin]` — un chemin VIDE = déjà au contact — ou `null` si personne
     * n'est atteignable. Point de passage UNIQUE de la cible d'une marche : l'approche ordinaire
     * (`jouerMonstreEveille()`) et le pas qui suit un sort de Dread (`avancerApresSortDread()`) s'y fient.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return array{0: EtatPersonnageQuete|GroupeMercenaire, 1: list<array{x: int, y: int}>}|null
     */
    private function cibleLaPlusProche(Quete $quete, InstanceMonstre $instance, Collection $cibles, Grille $grille, bool $diagonalesMonstre): ?array
    {
        $meilleure = null; // [etat héros | GroupeMercenaire, chemin]
        // FIGURE IMMOBILE (déplacement 0 : tourelle, Bloomrot Scion) : aucun chemin à calculer, elle
        // ne frappe que ce qui est déjà à sa portée — jamais un faux « avance de 0 case » au fil.
        $immobile = $instance->monstre->estImmobile();

        // ⚠ UNE CASE D'ARRIVÉE TENUE PAR UNE AUTRE FIGURE N'EN EST PAS UNE (partie réelle, 2026-11-06 : « Il y avait
        // 3 monstres qui pouvaient m'attaquer et seulement 1 l'a fait »). `$grille` est celle du PASSAGE, où les monstres
        // se franchissent : la case de l'Orque déjà au contact y comptait comme arrivée, souvent la plus courte. Le
        // Fimir et le Zombie la choisissaient, ne pouvaient pas s'y arrêter (`derniereCaseOuSArreter()`, grille réelle),
        // reculaient jusqu'à leur départ et passaient leur tour, une case libre au contact à un pas. On ne retient donc
        // que les cases où la figure peut réellement S'ARRÊTER, sur la grille réelle — la même que la règle d'arrêt.
        $reelle = $immobile ? null : $this->grille($quete, exceptInstanceId: $instance->id);

        foreach ([...$cibles->all(), ...$this->alliesCiblables($quete)->all()] as $cible) {
            if ($this->heroAuContact($instance, (int) $cible->position_x, (int) $cible->position_y, $diagonalesMonstre)) {
                if ($meilleure === null || $meilleure[1] !== []) {
                    $meilleure = [$cible, []];
                }

                continue;
            }

            if ($immobile) {
                continue;
            }

            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                $cx = (int) $cible->position_x + $dx;
                $cy = (int) $cible->position_y + $dy;

                // Mare, Brasier : on ne s'y arrête pas — une case voisine du héros
                // qui est l'une des deux n'est pas une case d'arrivée possible.
                if ($grille->arretInterditParTerrain($cx, $cy)) {
                    continue;
                }

                // Occupée par une figure (un autre monstre, un héros, un allié) ou infranchissable : pas une arrivée.
                if ($reelle !== null && ! $reelle->estTraversable($cx, $cy)) {
                    continue;
                }

                // Mode classique (lot E2, trouvé avec *First Light* q. 4 F) : une case voisine du héros À TRAVERS UN MUR n'est pas une
                // place d'attaque — le mur coupe le contact (`Grille::sontAdjacentes(carte:)`). Sans ce garde, un monstre posé de
                // l'autre côté du mur se croyait arrivé (chemin vide) et ne faisait jamais le tour. Propre aux murs EN ARÊTES : une
                // carte générée (RPG) a des murs d'une case et des portes dans leur propre case, deux voisines n'y sont jamais
                // séparées par un mur (`Grille::auContact()`) — vérifié le 2026-11-28, pas de défaut en RPG.
                if ($quete->estConstruite() && ! Grille::sontAdjacentes((int) $cible->position_x, (int) $cible->position_y, $cx, $cy, carte: $quete->carte)) {
                    continue;
                }

                $chemin = $grille->chemin((int) $instance->position_x, (int) $instance->position_y, $cx, $cy);

                if ($chemin !== null && ($meilleure === null || ($meilleure[1] !== [] && count($chemin) < count($meilleure[1])))) {
                    $meilleure = [$cible, $chemin];
                }
            }
        }

        return $meilleure;
    }

    /**
     * LA MARCHE d'un monstre vers la case retenue : le trajet tronqué aux chausse-trappes, le pas que la figure peut
     * payer, la case d'arrêt légale (`derniereCaseOuSArreter()`), la trace de la marche pour la table
     * (`mouvementsAnime`), puis le brasier. UN seul point de passage : l'approche ordinaire ET le pas qui suit un
     * sort de Dread (*Against the Ogre Horde* p. 10) marchent par ici. Ne journalise rien : l'appelant publie le
     * `deplacement`, et ne le publie que s'il y a eu un trajet.
     *
     * @param  list<array{x: int, y: int}>  $chemin  le chemin vers la cible, sans la case de départ
     * @param  array<string, mixed>  $acteur
     * @return array{depart: array{x: int, y: int}, chemin: list<array{x: int, y: int}>, brulure: array<string, mixed>|null, deplacement: array<string, mixed>}
     */
    private function marcheVersLaCible(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Grille $grille, array $chemin, string $nomMonstre, array $acteur): array
    {
        // Se rapprocher : déplacement fixe du catalogue, le long du chemin. LA RÈGLE de la marche (chausse-trappes, pas
        // affordables, emprise, case d'arrêt) est `trajetDeLaMarche()` — la même que celle qui publie les destinations
        // (`destinationsMonstreArene()`) : aucune copie ici (2026-11-12).
        $departMonstre = ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y];
        $trajet = $chemin === []
            ? ['chemin' => [], 'arrivee' => null]
            : $this->trajetDeLaMarche($quete, $instance, $grille, $this->grille($quete, exceptInstanceId: $instance->id), $chemin, enMarche: true);

        if ($trajet['arrivee'] !== null) {
            $instance->update(['position_x' => $trajet['arrivee']['x'], 'position_y' => $trajet['arrivee']['y']]);
        }

        // Sous-chemin réellement parcouru (jusqu'à l'arrivée incluse).
        $cheminParcouruMonstre = $trajet['chemin'];

        // « Remove the tile from the board if a creature ends their turn on
        // it. » Le monstre ne bouge plus après ce point — attaquer ne déplace
        // personne —, donc sa case est bien celle où il finit son tour.
        // TRAPPE DE TÉLÉPORTATION (monstre) : « Any hero or monster landing on one of these
        // squares immediately moves to the other trap door square » (F7539 p. 15 note A). Le
        // monstre qui a MARCHÉ jusqu'à l'entrée est porté sur la jumelle — même test d'arrivée
        // que le héros (jumelle découverte et libre) —, et son tour s'achève : pas de dé, pas de
        // frappe (« the hero's or monster's turn is over »).
        $teleportation = null;
        $arriveeMonstre = ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y];

        if ($cheminParcouruMonstre !== [] && $grille->estPortail($arriveeMonstre['x'], $arriveeMonstre['y'])) {
            $jumelle = $grille->jumellePortail($arriveeMonstre['x'], $arriveeMonstre['y']);

            // ⚠ Libre sur la grille RÉELLE, emprise entière (2026-10-31) : `$grille` est celle du passage, où les autres
            // monstres se franchissent — la jumelle tenue par un autre monstre passait pour libre, et une figure de deux
            // cases n'y vérifiait que son ancre.
            if ($jumelle !== null
                && $this->salleDecouverte($quete, $quete->sallesDecouvertes(), $jumelle['x'], $jumelle['y'])
                && $this->empriseOuSArreter($quete, $this->grille($quete, exceptInstanceId: $instance->id), $instance, $jumelle, $instance->monstre->emprise())) {
                $teleportation = ['de' => $arriveeMonstre, 'vers' => $jumelle];
                $instance->update(['position_x' => $jumelle['x'], 'position_y' => $jumelle['y']]);
            }
        }

        $this->retirerChausseTrappeSous($quete, $instance->position_x, $instance->position_y);

        // Animation case-par-case (table) : le trajet du monstre est enregistré
        // ICI — avant la branche d'attaque — pour couvrir aussi le cas
        // « s'approche PUIS frappe » dans le même tour (sinon la figurine se
        // téléporterait avant de frapper).
        if ($cheminParcouruMonstre !== []) {
            $this->mouvementsAnime[] = [
                'type' => 'monstre',
                'id' => (int) $instance->id,
                'depart' => $departMonstre,
                'chemin' => $cheminParcouruMonstre,
            ];
        }

        $brulure = $this->blesserMonstreSurLeChemin($groupe, $quete, $instance, $cheminParcouruMonstre, $acteur);

        $deplacement = [
            'type' => 'deplacement_monstre',
            'id' => $instance->id,
            'monstre' => $nomMonstre,
            'depart' => $departMonstre,
            'chemin' => $cheminParcouruMonstre, // animation case-par-case (table)
            'vers' => ['x' => $instance->position_x, 'y' => $instance->position_y],
        ];

        // Une téléportation par trappe s'annonce dans le payload même du déplacement : le fil la lit là.
        if ($teleportation !== null) {
            $deplacement['teleportation'] = $teleportation;
        }

        return [
            'depart' => $departMonstre,
            'chemin' => $cheminParcouruMonstre,
            'brulure' => $brulure,
            'teleportation' => $teleportation,
            'deplacement' => $deplacement,
        ];
    }

    /**
     * Le mode de franchissement d'une figure qui marche : Éthéré (murs, portes, mobilier et figures s'effacent) ou
     * Agile (le mobilier et les figures seulement). Un seul endroit : l'approche ordinaire et le pas qui suit un
     * sort le lisent de la même façon.
     */
    private function appliquerModeDeMarche(Grille $grille, InstanceMonstre $instance): void
    {
        if ($this->dread->aCapacite($instance, 'ethere')) {
            $grille->autoriserEthere();
        } elseif ($this->dread->aCapacite($instance, 'agile')) {
            $grille->autoriserFranchissement();
        } elseif ($this->dread->aCapacite($instance, 'traverse_murs')) {
            // Mode classique, lot E2 (*First Light* q. 4 F : « The undead in this room may pass through walls into areas already
            // discovered by the heroes ») : les murs et la roche seulement — figures et meubles bloquent toujours.
            $grille->autoriserLaRoche();
        }
    }

    /**
     * Une figure qui FRANCHIT (éthéré, agile, ou qui traverse les murs) : elle ne s'arrête que dans une zone découverte
     * (`derniereCaseOuSArreter()`, `empriseOuSArreter()`) — un seul endroit pour la liste.
     */
    private function estTraversant(InstanceMonstre $instance): bool
    {
        return $this->dread->aCapacite($instance, 'ethere') || $this->dread->aCapacite($instance, 'agile')
            || $this->dread->aCapacite($instance, 'traverse_murs');
    }

    /**
     * Le SORCIER qui vient de lancer peut encore MARCHER, jamais frapper (*Against the Ogre Horde* p. 10 : « they may
     * take their movement but may not make a weapon attack in the same turn »). Décision de René (2026-10-16) : le
     * sort part de la case où il se tient, puis il avance vers le héros ou l'allié le plus proche, sans frapper. Le
     * pas est `marcheVersLaCible()` — la marche ordinaire d'un monstre, pièges et brasier compris.
     *
     * Pas de pas : aucun sort lancé ce tour ; la capacité `mouvement_apres_sort` n'est pas portée ; un Draconic
     * Flight a déjà volé (`vol_draconique`, ses jambes se sont jouées dans `jouerTourDread()`) ; un sort l'a déjà
     * déplacé (*Fuite* le téléporte : sa case a changé pendant le tour) ; il est enchaîné (« may not move ») ou
     * immobile ; personne à rejoindre, ou déjà au contact.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array{x: int, y: int}  $positionAvant  la case du lanceur AVANT son tour de Dread
     * @param  array<string, mixed>  $action  le tour de Dread joué (un sort, éventuellement précédé de la régénération)
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function avancerApresSortDread(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        array $action,
        array $positionAvant,
        string $nomMonstre,
        array $acteur,
    ): array {
        if (! MoteurDread::contientUnSortLance($action)
            || ! $this->dread->aCapacite($instance, 'mouvement_apres_sort')
            || $this->dread->aCapacite($instance, 'vol_draconique')
            || (int) $instance->position_x !== $positionAvant['x']
            || (int) $instance->position_y !== $positionAvant['y']
            || $instance->monstre->estImmobile()
            || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENCHAINE)) {
            return $action;
        }

        $grille = $this->grille($quete, exceptInstanceId: $instance->id, franchitAllies: true);
        $this->appliquerModeDeMarche($grille, $instance);
        $meilleure = $this->cibleLaPlusProche(
            $quete, $instance, $cibles, $grille, $this->dread->aCapacite($instance, 'attaque_diagonale'),
        );

        // Personne à rejoindre, ou déjà au contact : rien à marcher.
        if ($meilleure === null || $meilleure[1] === []) {
            return $action;
        }

        $marche = $this->marcheVersLaCible($groupe, $quete, $instance, $grille, $meilleure[1], $nomMonstre, $acteur);

        // Une marche qui ne se fait pas ne se publie pas. Une marche faite se journalise et se publie — y compris quand une
        // brûlure la termine : elle ne disparaît plus du fil (contrat « Une activation de monstre publie TOUT », 2026-11-12).
        if ($marche['chemin'] === []) {
            return $action;
        }

        Journal::ajouter($groupe, 'action', $marche['deplacement'], $acteur);

        if ($marche['brulure'] !== null && $marche['brulure']['vaincu']) {
            return $this->actionsEnchainees($action, $this->enchainerMarche($marche, $marche['brulure']));
        }

        return $this->actionsEnchainees($action, $marche['deplacement']);
    }

    /**
     * Deux actions d'un même tour, dans l'ordre où elles se sont produites — `actions_composites` (la régénération
     * puis le sort, le sort puis la marche, la marche puis la frappe).
     *
     * ⚠ Les DEUX côtés sont étalés (2026-11-12) : un composite emboîté dans un composite échappe à la phase des monstres,
     * qui ne défait qu'un niveau, et la table n'en lit pas les scènes.
     *
     * @param  array<string, mixed>  $premiere
     * @param  array<string, mixed>  $suivante
     * @return array<string, mixed>
     */
    private function actionsEnchainees(array $premiere, array $suivante): array
    {
        $avant = ($premiere['type'] ?? null) === 'actions_composites' ? (array) $premiere['actions'] : [$premiere];
        $apres = ($suivante['type'] ?? null) === 'actions_composites' ? (array) $suivante['actions'] : [$suivante];

        return ['type' => 'actions_composites', 'actions' => [...$avant, ...$apres]];
    }

    /**
     * UN HÉROS vient d'attaquer ou de viser par un sort cette figure : le météore est-il dû ? (`MoteurMeteore`).
     * Le seul point qui empile un météore ; appelé par `frapper()` et `sousReactionMj()`, après la résolution.
     */
    private function meteoreDu(InstanceMonstre $cible, Personnage $heros): void
    {
        $meteore = app(MoteurMeteore::class)->declencheur($cible);

        if ($meteore !== null) {
            $this->meteoresDus[] = [
                'instance_id' => (int) $cible->id,
                'heros_id' => (int) $heros->id,
                'des_attaque' => $meteore['des_attaque'],
            ];
        }
    }

    /**
     * LES MÉTÉORES DUS par l'action qui vient de se jouer, résolus maintenant — et rendus (le fil et la scène les
     * lisent comme `coups_de_corne`). Public : la RIPOSTE hors tour (`MoteurReactions::riposter()`) est aussi une
     * attaque de héros, et la fin de sa résolution la joue ici.
     *
     * Un météore ne part que si la figure est TOUJOURS EN JEU (`actif`) : la chute du Dragon achève Qwindrak, et la
     * victoire n'a pas de météore. Un héros déjà tombé ne reçoit rien. Le coup passe par `resoudreAttaqueMonstre()`
     * — dés, défense réelle, dégâts par `MoteurDegats::infligerAHeros()`, journal — avec 2 dés, ou le nombre lu.
     *
     * @return list<array<string, mixed>>
     */
    public function resoudreMeteoresDus(Groupe $groupe, Quete $quete): array
    {
        $dus = $this->meteoresDus;
        $this->meteoresDus = [];
        $rendus = [];

        foreach ($dus as $du) {
            $instance = InstanceMonstre::with('monstre', 'origine', 'quete')->find($du['instance_id']);
            $etat = $quete->etatsPersonnages()->with('personnage')->where('personnage_id', $du['heros_id'])->first();

            if ($instance === null || $etat === null || $instance->etat !== 'actif' || $etat->tombe) {
                continue;
            }

            $nom = $instance->nomAffiche();
            $acteur = ['type' => 'monstre', 'id' => $instance->id, 'nom' => $nom];

            // Portée « distance » : un météore est LANCÉ de loin (« hurls a meteor at them »). Les talents de défense
            // contre les tirs s'y appliquent donc, comme à tout projectile — la règle, pas une exception.
            $rendus[] = $this->resoudreAttaqueMonstre(
                $groupe, $instance, $etat, $du['des_attaque'], $acteur, $nom,
                portee: 'distance', meteore: true,
            );
        }

        return $rendus;
    }

    /**
     * Une attaque d'un monstre contre un héros adjacent (moteur seul). La défense
     * intègre les buffs de sorts (Peau de Pierre : bonus_des_defense). Met à jour
     * les PV, réveille la cible, marque la chute (C4), journalise et diffuse le bark.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreAttaqueMonstre(
        Groupe $groupe,
        InstanceMonstre $instance,
        EtatPersonnageQuete $cible,
        int $desAttaque,
        array $acteur,
        string $nomMonstre,
        string $portee = 'corps_a_corps',
        bool $tourelle = false,
        // DÉFI DU CHEVALIER non relevé (`refuse` | `expire` | `impossible`) : la frappe
        // du surgissement, donnée au fouilleur à la réponse. `null` = pas de défi.
        ?string $apresDefi = null,
        // LE MÉTÉORE de Qwindrak (`MoteurMeteore`) : la MÊME résolution, dite comme telle au fil et à la table.
        bool $meteore = false,
    ): array {
        $personnage = $cible->personnage;

        // `bonus_des_defense` CONDITIONNÉ à la première attaque (Garde tenace du
        // nain, Écorce du druide, Esquive du rogue, Garde haute du chevalier,
        // Refrain vaillant du barde) : la PREMIÈRE attaque subie de la quête,
        // faute de notion de « combat » distincte (départ playtest — voir
        // migration ajouter_garde_tenace_utilisee).
        $bonusGardeTenace = 0;
        if (! $cible->garde_tenace_utilisee) {
            $bonusGardeTenace = $this->talents->valeur(
                $personnage, 'bonus_des_defense', ['condition' => 'premiere_attaque_du_combat'],
            );

            if ($bonusGardeTenace > 0) {
                $cible->update(['garde_tenace_utilisee' => true]);

                // Un talent qui s'active tout seul se VOIT (2026-09-25). Le
                // NŒUD ne sert qu'à nommer l'annonce (`noeud()` rend le
                // premier porteur) — la RÈGLE reste `valeur()`, sa somme.
                $noeudGardeTenace = $this->talents->noeud(
                    $personnage, 'bonus_des_defense', ['condition' => 'premiere_attaque_du_combat'],
                );

                if ($noeudGardeTenace !== null) {
                    $this->annonces->annoncer($personnage, $noeudGardeTenace, MotsClesTalent::avantage((array) $noeudGardeTenace->effet));
                }
            }
        }

        // Tacticien (Jungles of Delthrak) : +1 dé contre une cible FLANQUÉE,
        // c'est-à-dire au contact d'un second monstre. Le tacticien lui-même ne
        // compte pas comme son propre flanc.
        // ⚠ Le TACTICIEN seul — « These monsters […] roll 1 additional Attack die when targeting a hero adjacent or diagonal
        // to another monster » (p. 48). Du 2026-08-10 au 2026-11-27, le bonus n'exigeait pas la capacité : TOUT monstre au
        // flanc gagnait le dé, en RPG comme ailleurs (corrigé partout, René 2026-11-27). La diagonale ne compte qu'en mode
        // classique (`MoteurDread::cibleFlanquee()`).
        $bonusFlanc = $this->dread->aCapacite($instance, 'tacticien')
            && $this->dread->cibleFlanquee($instance->quete, $instance, $cible) ? 1 : 0;

        // ---- Talents de la GRILLE, côté défense -----------------------------
        //
        // `bonus_des_defense_contre_distance` (Esquive dansante de l'elfe, Pas
        // de danse du barde) : contre un TIR seulement.
        $bonusContreTir = $portee === 'distance'
            ? $this->talents->valeur($personnage, 'bonus_des_defense_contre_distance')
            : 0;

        // `bonus_des_defense_allie_adjacent` (Bannière du chevalier) : le
        // porteur protège ses VOISINS, jamais lui-même — la carte parle de ceux
        // qui se tiennent à son contact, et se l'accorder ferait du chevalier
        // un tank passif de plus alors que c'est un talent de soutien.
        //
        // `malus_des_monstre_adjacent` (Regard qui glace du barbare, Œil vitreux
        // du warlock, Mot qui blesse du barde) : le monstre attaque avec moins
        // de dés dès qu'un porteur se tient à SON contact — le porteur peut
        // être la cible elle-même, la peur n'a pas à choisir sa victime.
        $bonusBanniere = 0;
        $malusRegard = 0;

        if ($instance->quete !== null) {
            $bonusBanniere = $this->sommeChezLesVoisins(
                $instance->quete, $cible, 'bonus_des_defense_allie_adjacent',
            );

            $malusRegard = $this->talents->valeur($personnage, 'malus_des_monstre_adjacent')
                + $this->sommeChezLesVoisins($instance->quete, $cible, 'malus_des_monstre_adjacent');
        }

        // Les deux volées sont NOMMÉES plutôt que calculées dans l'appel : le
        // *Bouclier de l'Aube* rejoue exactement ce jet-ci, et recomposer les
        // sept bonus à la résolution de la réaction aurait été une seconde
        // vérité, donc une dérive garantie.
        // *Feux de l'Effroi* (carte *Dreadlights*) : « All monsters roll one
        // ADDITIONAL Attack die when attacking the affected hero. » La seule
        // condition du catalogue dont l'effet profite à l'adversaire de son
        // porteur, d'où une lecture ici, du côté de l'assaillant.
        $bonusDesignation = $this->dread->bonusAttaqueContre($personnage);

        $volee = max(0, $desAttaque + $bonusFlanc + $bonusDesignation - $malusRegard);
        $defenseDetail = $this->sorts->desDefenseHerosDetail($personnage);
        $garde = $defenseDetail['total'] + $bonusGardeTenace + $bonusContreTir + $bonusBanniere;

        // Modificateurs de jet SANS événement propre (groupe 3, 2026-09-25) :
        // Léger sur ses pieds vient de `desDefenseHerosDetail()`, les autres se
        // nomment ici car eux seuls savent qui les porte (le porteur, ou un
        // voisin pour Bannière / Regard qui glace).
        $modificateurs = $defenseDetail['modificateurs'];

        if ($bonusContreTir > 0) {
            $noeudContreTir = $this->talents->noeud($personnage, 'bonus_des_defense_contre_distance');

            if ($noeudContreTir !== null) {
                $modificateurs[] = ['source' => $noeudContreTir->nom, 'valeur' => $bonusContreTir, 'sur' => 'defense'];
            }
        }

        if ($instance->quete !== null) {
            foreach ($this->detailChezLesVoisins($instance->quete, $cible, 'bonus_des_defense_allie_adjacent') as $entree) {
                $modificateurs[] = ['source' => $entree['nom'], 'valeur' => $entree['valeur'], 'sur' => 'defense'];
            }
        }

        $noeudRegard = $this->talents->noeud($personnage, 'malus_des_monstre_adjacent');
        if ($noeudRegard !== null) {
            $valeurRegard = (int) ($noeudRegard->effet['valeur'] ?? 0);

            if ($valeurRegard !== 0) {
                $modificateurs[] = ['source' => $noeudRegard->nom, 'valeur' => -$valeurRegard, 'sur' => 'attaque'];
            }
        }

        if ($instance->quete !== null) {
            foreach ($this->detailChezLesVoisins($instance->quete, $cible, 'malus_des_monstre_adjacent') as $entree) {
                $modificateurs[] = ['source' => $entree['nom'], 'valeur' => -$entree['valeur'], 'sur' => 'attaque'];
            }
        }

        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: $volee,
            desDefense: $garde,
            typeDefenseur: TypeFigurine::Heros,
            pvBodyDefenseur: (int) $personnage->pv_body,
        );

        // MALÉDICTION DE L'ORACLE (First Light, FL-Q p. 6, lot C) : Zargon
        // force, à la première occasion éligible de la quête, la relance
        // COMPLÈTE de cet échange et garde le résultat le pire pour le héros
        // — ici, le plus de dégâts subis. AVANT `infligerAHeros()` : la
        // réaction hors tour (Dark Wings, Bouclier de l'Aube, Bénédiction de
        // l'Oracle…) doit voir le jet DÉJÀ maudit, jamais l'inverse.
        $maledictionOracle = $this->oracle->appliquerSiMaudit(
            $resultat, true, $volee, $garde, $personnage, $cible, $this->des,
        );
        $resultat = $maledictionOracle['resultat'];

        // TROPHÉES D'ARÈNE (lot T4) : Zargon ajoute un crâne « quand le jet n'est pas déjà gagné » (René, 2026-11-09) —
        // le héros ne tombe pas déjà, et la tuile ajoute des dégâts. Le jet retenu est recompté, faces inchangées.
        if ($groupe->estEnTournoi() && $instance->quete !== null) {
            $touchesBonus = app(\App\Partie\Arene\TropheesArene::class)->cranesDuDefender(
                $groupe, $instance->quete, $nomMonstre,
                $resultat->touches, $resultat->boucliers, $resultat->degats, (int) $personnage->pv_body,
            );

            if ($touchesBonus > 0) {
                $resultat = (new Combat($this->des))->resoudreAttaque(
                    desAttaque: count($resultat->facesAttaque),
                    desDefense: count($resultat->facesDefense),
                    typeDefenseur: TypeFigurine::Heros,
                    pvBodyDefenseur: (int) $personnage->pv_body,
                    facesAttaqueImposees: $resultat->facesAttaque,
                    facesDefenseImposees: $resultat->facesDefense,
                    touchesBonus: $touchesBonus,
                );
            }
        }

        $subis = $this->degats->infligerAHeros(
            $personnage, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_MONSTRE,
            // `instance_id` : *Représailles* (Berserker) rend le coup à CE
            // monstre-là — un nom d'affichage ne suffit pas à le retrouver.
            // `des_attaque`/`des_defense` : le Bouclier de l'Aube relance.
            [
                'monstre' => $instance->nomAffiche(),
                'instance_id' => (int) $instance->id,
                'des_attaque' => $volee,
                'des_defense' => $garde,
                // VISION DU FUTUR (2026-10-08) : le jet TEL QU'IL EST TOMBÉ — la
                // volée du monstre, que la relance garde, et celle du héros, qu'elle
                // remplace. Les faces FINALES (Malédiction de l'Oracle comprise).
                'faces_attaque' => $resultat->pourJournal()['faces_attaque'],
                'faces_defense' => $resultat->pourJournal()['faces_defense'],
                'touches' => $resultat->touches,
                'boucliers' => $resultat->boucliers,
            ],
        );

        // `reduction_degats` (Cuir tanné, Peau de fer, Rempart) : calculé À
        // L'INTÉRIEUR de `infligerAHeros()`, seul endroit qui sait ce qui a
        // RÉELLEMENT été retenu — jamais recalculé ici.
        $modificateurs = [...$modificateurs, ...$this->degats->dernierModificateurs()];

        $this->sorts->reveillerHeros($personnage); // être attaqué réveille (Endormi)

        // Parade spectaculaire : 2 boucliers blancs rechargent *Inspiring Tale*
        // chez les héros qui EN SONT TÉMOINS (le défenseur excepté).
        if ($cible->quete !== null) {
            $this->sorts->regainSurParade($cible->quete, $personnage, array_map(
                fn ($face) => $face->value, $resultat->facesDefense,
            ));
        }

        // Le héros vient de se défendre : les buffs `prochaine_defense`
        // (Potion de défense) sont dépensés ici. Ce déclencheur N'EXISTAIT PAS —
        // aucun chemin ne retirait un bonus de défense, et une durée 0 n'étant
        // jamais décrémentée, le bonus valait pour toute la campagne.
        $this->sorts->expirerBuffs($personnage, DureeEffet::PROCHAINE_DEFENSE);

        // Venimeux : le venin ne passe que si le coup a porté — donc sur les
        // dégâts RÉELLEMENT subis, pas sur ceux qu'annonçait le jet : un coup
        // annulé n'empoisonne pas.
        $venin = $subis > 0 && $this->dread->appliquerVenin($instance, $personnage);

        if ((int) $personnage->pv_body === 0 && $subis > 0) {
            $cible->update(['tombe' => true]); // C4 : occupe sa case, relevable
        }

        // Étreinte du Yéti (doc 18 §2) : « dès qu'il inflige au moins 1 Body
        // Point, agrippe le héros ». Ce coup qui ÉTABLIT la prise reste un jet
        // d'attaque/défense NORMAL comme celui-ci — seuls les tours suivants
        // deviennent automatiques (`saignerParConditions()`) et n'attaquent
        // plus (`jouerMonstre()`, via `MoteurDread::victimeDeLetreinte()`).
        // ⚠ Jamais sur une cible déjà tombée : un héros à terre n'a plus de
        // tour à perdre, la prise n'aurait rien à priver.
        $etreinteEtablie = $subis > 0 && ! $cible->tombe && $this->dread->aCapacite($instance, 'etreinte');

        if ($etreinteEtablie) {
            $this->dread->etablirEtreinte($instance, $personnage);
        }

        // Les conditions que CE coup vient de poser sur le héros, décidées ICI et
        // publiées avec lui : le fil les dit à la suite du coup (`conditions_posees`).
        // Chaque condition posée par un coup de monstre s'ajoute à cette liste, à
        // l'endroit où elle est posée — sinon le héros subit un état que rien n'annonce.
        // LA MORSURE DU LOUP-GAROU (F7539 PDF 6, p. 10) : un coup qui PORTE maudit le héros, sans jet (`MaledictionLoupGarou::morsure()`).
        $maudit = $subis > 0 && app(MaledictionLoupGarou::class)->morsure($instance, $personnage);

        $conditionsPosees = array_values(array_filter([
            $venin ? $this->dread->conditionPosee(MoteurDread::CONDITION_ENVENIME) : null,
            $etreinteEtablie ? $this->dread->conditionPosee(MoteurDread::CONDITION_AGRIPPE) : null,
            $maudit ? $this->dread->conditionPosee(MaledictionLoupGarou::CONDITION) : null,
        ]));

        // Tacticien : « peut bouger AVANT *et* APRÈS son action ». Le second
        // mouvement est une PERMISSION, pas une obligation — c'est donc à nous
        // de décider ce qu'il en fait. Choix retenu : le décrochage. Il se
        // retire du contact après avoir frappé, ce qui est tout l'intérêt de
        // pouvoir bouger deux fois et donne au raptor sa morsure fuyante.
        $repli = $this->dread->aCapacite($instance, 'tacticien')
            ? $this->replierTacticien($instance)
            : null;

        // *Hammer of Ruin* : « if an attack from the spellcaster does not result
        // in the enemy losing at least 1 Body Point, the spell is broken » — sur
        // les PV RÉELLEMENT retirés (`$subis`), réductions de talent comprises.
        $marteau = $this->dread->apresAttaqueDuLanceur($instance, $subis);

        $payload = [
            'type' => 'attaque_monstre',
            'monstre' => $nomMonstre,
            ...($marteau !== null ? ['marteau_brise' => true] : []),
            // EN DIAGONALE (Assassin, `attaque_diagonale`) : le fil et la table le disent (2026-11-06).
            ...(self::enDiagonale($instance->position_x, $instance->position_y, $cible->position_x, $cible->position_y)
                ? ['diagonale' => true] : []),
            // ⚠ L'INSTANCE, pas seulement le nom : c'est elle qui porte le
            // portrait dynamique d'un boss (`dyn/monstre/{instance_id}-{monstre_id}`), et le
            // nom AFFICHÉ est celui de l'habillage IA — il ne retrouve donc
            // aucune ligne de catalogue. Lu par `SceneDeTable` (.table.scene).
            'instance_id' => $instance->id,
            // ⚠ Journalisé, pas seulement renvoyé : le `portee` était posé sur la
            // charge utile APRÈS `Journal::ajouter`, donc le fil de combat de la
            // table ne distinguait pas un TIR d'un coup de mêlée. C'est pourtant
            // toute la différence pour un archer — 4 dés contre 1.
            'portee' => $portee,
            // TOURELLE : le tir d'une figure immobile (`MotsClesAdversaires::TOURELLE`), dit comme
            // tel au fil — « fait feu depuis son poste », jamais un coup de mêlée ni un archer qui
            // aurait pu bouger.
            ...($tourelle ? ['tourelle' => true] : []),
            // Frappe due après un défi du Chevalier non relevé : le fil dit pourquoi
            // la bête se retourne contre ce héros-là (`JournalCombat::attaqueMonstre()`).
            ...($apresDefi !== null ? ['apres_defi' => $apresDefi] : []),
            // MÉTÉORE de Qwindrak : une attaque de figure dite « météore » au fil et à la table, jamais un coup de mêlée.
            ...($meteore ? ['meteore' => true] : []),
            'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
            'bonus_garde_tenace' => $bonusGardeTenace,
            'bonus_flanc' => $bonusFlanc,
            'venin' => $venin,
            'conditions_posees' => $conditionsPosees,
            'repli' => $repli,
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'malediction_oracle' => $maledictionOracle['detail'],
            'degats' => $subis,
            'pv_body_apres' => (int) $personnage->pv_body,
            'cible_tombee' => (int) $personnage->pv_body === 0 && $subis > 0,
            // Étreinte du Yéti : annoncée sur CE coup, puisque c'est lui qui la
            // déclenche — un effet automatique que rien n'annonce est injouable.
            'etreinte_etablie' => $etreinteEtablie,
            // ⚠ LES FACES DU JET, qui manquaient ici (2026-09-14). Le contrat
            // promet depuis toujours que `.combat.journal` porte les dés « y
            // compris ceux des MONSTRES » — mais ce chemin-ci ne publiait que
            // `touches`/`boucliers`, des totaux. Le fil affichait donc « 2 crânes
            // / 1 bouclier » sans jamais montrer la volée, et la scène de table
            // n'avait aucun dé à rendre sur le coup qu'on venait d'encaisser.
            // Les chemins de MoteurDread, eux, la publiaient déjà : une même
            // promesse tenue d'un côté et pas de l'autre.
            ...$resultat->pourJournal(),
            ...($modificateurs !== [] ? ['modificateurs' => $modificateurs] : []),
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        // Bark d'ambiance : cri d'attaque du monstre, best-effort.
        $this->diffuserBark($groupe, $instance, 'attaque');

        return $payload;
    }

    /**
     * DEUX ATTAQUES par tour — « The Polar Warbear attacks once with its mighty
     * paw and once with its spiked mace. Two attacks can be made against one
     * opponent or one attack can be made against each of two different
     * opponents » (The Frozen Horror, p. 37 ; `docs/plan-correctifs-2026-10-04.md`
     * C4). Remplace `choix_attaque`, une mécanique DE NOUS (coup massif / double
     * selon les PV) que la carte ne connaît pas.
     *
     * ⚠ UN SEUL jet de défense par héros : « A hero attacked by a monster with
     * multiple attacks (such as the Polar Warbear), however, gets only 1 defend
     * roll against that monster per turn, no matter how many of the monster's
     * attacks are directed at the hero » (p. 9). Deux attaques de N dés contre
     * une défense valent EXACTEMENT une attaque de 2N dés contre une défense
     * (les dés sont indépendants) : c'est ainsi qu'on les résout.
     *
     * La carte laisse la répartition au MJ ; c'est donc le MOTEUR qui la tient,
     * par une règle fixe : un AUTRE héros debout au contact → une attaque sur
     * chacun ; sinon les deux sur la cible, en un seul jet. Jamais le LLM.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function deuxAttaques(
        Groupe $groupe,
        InstanceMonstre $instance,
        EtatPersonnageQuete $cible,
        Collection $cibles,
        array $acteur,
        string $nomMonstre,
    ): array {
        $seconde = $cibles->first(fn (EtatPersonnageQuete $c) => $c->id !== $cible->id
            && ! $c->tombe
            && $this->heroAuContact($instance, (int) $c->position_x, (int) $c->position_y));

        if ($seconde === null) {
            $action = $this->resoudreAttaqueMonstre(
                $groupe, $instance, $cible, 2 * $instance->attaqueEffective(), $acteur, $nomMonstre,
            );
            $action['mode'] = 'deux_attaques';
            $action['repartition'] = 'une_cible';

            return $action;
        }

        $actions = [];

        foreach ([$cible, $seconde] as $coup => $visee) {
            $action = $this->resoudreAttaqueMonstre(
                $groupe, $instance, $visee, $instance->attaqueEffective(), $acteur, $nomMonstre,
            );
            $action['mode'] = 'deux_attaques';
            $action['repartition'] = 'deux_cibles';
            $action['coup'] = $coup + 1;
            $actions[] = $action;
        }

        return ['type' => 'actions_composites', 'monstre' => $nomMonstre, 'actions' => $actions];
    }

    /**
     * Repositionnement d'un monstre à DISTANCE avant de tirer (René, 2026-08-23).
     *
     * ⚠ DÉCISION DE PORTAGE, pas une règle : aucun livret ne décrit d'IA, Zargon
     * joue ses monstres à vue. Ce qui la motive est en revanche dans les fiches —
     * l'Archer elfe attaque à **4 dés, 1 s'il est au contact**. Le moteur le
     * poussait pourtant au contact dans les deux cas : collé, il frappait en
     * mêlée sans décrocher ; sans ligne de mire, il visait une case ADJACENTE au
     * héros comme un corps-à-corps. Il se privait donc lui-même de son arme.
     *
     * Deux mouvements, dans cet ordre :
     *  1. **collé** → reculer le plus loin possible DANS SA SALLE, sur une case
     *     qui garde une ligne de mire ;
     *  2. **sans ligne de mire** → gagner une position de tir, la plus éloignée
     *     possible, plutôt que de refermer la distance.
     *
     * ⚠ Le recul est borné à **la salle courante** (René) : « le plus loin
     * possible » sans borne transforme l'archer en kiteur qu'un héros de mêlée
     * ne rattrape jamais dans un couloir, et la quête s'enlise. Dans un couloir
     * (hors de toute salle) il ne recule donc pas — il tire ou frappe sur place.
     *
     * Ne consomme PAS l'action : le monstre bouge puis tire, exactement comme un
     * corps-à-corps « s'approche PUIS frappe ».
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return array{depart: array{x: int, y: int}, chemin: list<array{x: int, y: int}>}|null
     */
    private function replacerTireur(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        Grille $grille,
        array $acteur,
        string $nomMonstre,
    ): ?array {
        if ($cibles->isEmpty() || $instance->monstre->grandeTaille()) {
            return null; // une grande figurine a son propre calcul d'emprise
        }

        $ix = (int) $instance->position_x;
        $iy = (int) $instance->position_y;

        $voit = fn (int $x, int $y, EtatPersonnageQuete $c): bool => $grille->ligneDeVue(
            $x, $y, (int) $c->position_x, (int) $c->position_y, figuresBloquent: true,
        );
        // ⚠ MÊME notion de contact que `heroAuContact()` — orthogonal, par le
        // point de passage `Grille::sontAdjacentes()`. Une définition plus large
        // ferait reculer le monstre sur une case que le moteur considère encore
        // au contact : il tirerait quand même en mêlée.
        $colle = fn (int $x, int $y): bool => $cibles->contains(
            fn (EtatPersonnageQuete $c) => Grille::sontAdjacentes($x, $y, (int) $c->position_x, (int) $c->position_y, carte: $quete->carte),
        );
        // Distance à l'ennemi le PLUS PROCHE : c'est elle qu'on maximise, pas la
        // somme — s'éloigner d'un héros en se collant à un autre n'est pas fuir.
        $ecart = fn (int $x, int $y): int => (int) $cibles->min(
            fn (EtatPersonnageQuete $c) => abs($x - (int) $c->position_x) + abs($y - (int) $c->position_y),
        );

        $auContact = $colle($ix, $iy);
        $enVue = $cibles->contains(fn (EtatPersonnageQuete $c) => $voit($ix, $iy, $c));

        if (! $auContact && $enVue) {
            return null; // déjà bien placé : il tire d'où il est
        }

        $salle = $auContact ? $this->salleAuPoint($quete, $ix, $iy) : null;

        if ($auContact && $salle === null) {
            return null; // couloir : pas de recul, il frappe sur place
        }

        $meilleure = null; // [clé, gain, chemin]

        foreach ($grille->casesAtteignables($ix, $iy, $instance->deplacementEffectif()) as $cle => $chemin) {
            [$x, $y] = array_map(intval(...), explode(',', $cle));

            if ($salle !== null && ! $this->dansSalle($salle, $x, $y)) {
                continue;
            }

            if (! $cibles->contains(fn (EtatPersonnageQuete $c) => $voit($x, $y, $c))) {
                continue; // une case sans ligne de mire ne sert à rien
            }

            if ($colle($x, $y)) {
                continue; // reculer pour se recoller n'est pas reculer
            }

            $gain = $ecart($x, $y);

            if ($meilleure === null || $gain > $meilleure[1] || ($gain === $meilleure[1] && count($chemin) < count($meilleure[2]))) {
                $meilleure = [$cle, $gain, $chemin];
            }
        }

        // Rien de mieux : encerclé, ou aucune case tirante hors contact. Il
        // frappe/tire d'où il est — un refus silencieux, jamais un tour perdu.
        // (Toute candidate retenue est déjà hors contact ET en vue : elle vaut
        // donc mieux que rester collé, et mieux que rester aveugle.)
        if ($meilleure === null) {
            return null;
        }

        $depart = ['x' => $ix, 'y' => $iy];
        [$cle, , $chemin] = $meilleure;
        [$dx, $dy] = array_map(intval(...), explode(',', $cle));

        $instance->update(['position_x' => $dx, 'position_y' => $dy]);

        $parcours = array_map(fn (array $c) => ['x' => (int) $c['x'], 'y' => (int) $c['y']], $chemin);

        // Animation case-par-case (table) : même canal que l'approche d'un
        // corps-à-corps, sinon l'archer se téléporterait en reculant.
        $this->mouvementsAnime[] = [
            'type' => 'monstre',
            'id' => (int) $instance->id,
            'depart' => $depart,
            'chemin' => $parcours,
        ];

        // ⚠ Sa PROPRE ligne de journal, comme `deplacement_monstre` pour une
        // approche. Un effet automatique que rien n'annonce est injouable : sans
        // elle, la figurine glisserait puis tirerait sans qu'aucune ligne
        // n'explique pourquoi elle a reculé. L'attaque, elle, se journalise à
        // part (type `combat`) — deux faits, deux entrées.
        $payload = [
            'type' => 'repli_tireur',
            'id' => $instance->id,
            'monstre' => $nomMonstre,
            'depart' => $depart,
            'chemin' => $parcours,
            'vers' => ['x' => $dx, 'y' => $dy],
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Salle (rectangle du plan) contenant un point, ou null s'il est en couloir.
     *
     * @return array{x: int, y: int, largeur: int, hauteur: int}|null
     */
    private function salleAuPoint(Quete $quete, int $x, int $y): ?array
    {
        foreach ((array) data_get($quete->carte?->grille, 'salles', []) as $s) {
            if ($this->dansSalle($s, $x, $y)) {
                return $s;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $salle */
    private function dansSalle(array $salle, int $x, int $y): bool
    {
        return $x >= (int) $salle['x'] && $x < (int) $salle['x'] + (int) $salle['largeur']
            && $y >= (int) $salle['y'] && $y < (int) $salle['y'] + (int) $salle['hauteur'];
    }

    /**
     * Une figure (héros OU allié) est-elle au CONTACT de ce monstre ? Le tir au choix
     * (`Monstre::aTirAuChoix()`) ne tire qu'à distance : dès qu'une figure le touche, il
     * frappe au corps-à-corps comme tout monstre.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     */
    private function figureAuContact(InstanceMonstre $instance, Collection $cibles, Quete $quete): bool
    {
        foreach ([...$cibles->all(), ...$this->alliesCiblables($quete)->all()] as $figure) {
            if ($this->heroAuContact($instance, (int) $figure->position_x, (int) $figure->position_y)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Comportement de tir d'un monstre à distance (3.4) : s'il a une LIGNE DE VUE
     * dégagée sur au moins un héros, il vise le plus avantageux (PV de Body les
     * plus faibles, puis le plus proche) et l'attaque — au contact en corps-à-corps
     * (dés d'attaque de mêlée, moindres) sinon à distance (`attaque_distance`).
     * Retourne null si AUCUNE cible n'est visible (→ approche standard de l'appelant).
     *
     * Le repli éventuel est joué AVANT par {@see self::replacerTireur()}, qui
     * pose sa propre ligne de journal — ici on ne fait plus que tirer.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    private function tirerSiCibleEnVue(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        Grille $grille,
        array $acteur,
        string $nomMonstre,
        bool $tourelle = false,
    ): ?array {
        $ix = (int) $instance->position_x;
        $iy = (int) $instance->position_y;

        // Ligne de TIR (doc 03 §36) : une figure interposée (héros OU monstre)
        // coupe la vue — un archer ne tire pas sur un héros caché DERRIÈRE
        // d'autres figures. `$grille` porte déjà l'occupation (FabriqueGrille).
        // Les ALLIÉS sont des cibles comme les héros (2026-10-04).
        $visibles = collect([...$cibles->all(), ...$this->alliesCiblables($quete)->all()])
            ->filter(fn ($c) => $grille->ligneDeVue($ix, $iy, (int) $c->position_x, (int) $c->position_y, figuresBloquent: true))
            ->values();

        if ($visibles->isEmpty()) {
            return null; // pas de ligne de tir → l'appelant fera approcher le monstre
        }

        // Cible la plus avantageuse : PV de Body les plus faibles (achever), puis
        // la plus proche (chemin le plus court ; inaccessible = très loin).
        //
        // ⚠ UNE seule closure, qui rend un couple. `sortBy([$f, $g])` n'est pas un
        // tri multi-critères par extraction de clé : dans la forme tableau, Laravel
        // appelle chaque callable comme un COMPARATEUR, `$f($a, $b)`. Une closure à
        // un seul paramètre y rendait donc les PV de `$a` en guise de résultat de
        // comparaison — toujours positifs, donc un ordre arbitraire, sans la moindre
        // erreur. Même défaut que celui corrigé dans `MoteurDread` le 2026-09-02 :
        // l'archer visait le héros ROBUSTE en ignorant celui à 1 PV.
        $cible = $visibles->sortBy(fn ($c) => [
            (int) ($c instanceof GroupeMercenaire ? $c->pv_body : $c->personnage->pv_body),
            $grille->distance($ix, $iy, (int) $c->position_x, (int) $c->position_y) ?? PHP_INT_MAX,
        ])->first();

        $adjacent = $this->heroAuContact($instance, (int) $cible->position_x, (int) $cible->position_y);

        // Au contact : corps-à-corps (valeur d'attaque de mêlée, un dé de moins par
        // construction du catalogue) ; à distance : dés d'`attaque_distance`.
        //
        // ⚠ UNE TOURELLE TIRE TOUJOURS : « it may launch a ball of fire of 3 Attack dice at any
        // one hero in its line of sight » ne distingue pas le héros collé de celui qui est loin.
        // Aux mêmes dés dans les deux cas, et la portée publiée est `distance` — c'est un TIR,
        // que le fil et la table doivent dire comme tel.
        $auContact = $adjacent && ! $tourelle;
        $desAttaque = $auContact
            ? $instance->attaqueEffective()
            : ($instance->attaqueDistanceEffective() ?? $instance->attaqueEffective());

        if ($cible instanceof GroupeMercenaire) {
            return $this->resoudreAttaqueMonstreSurAllie(
                $groupe, $quete, $instance, $cible, $desAttaque, $acteur, $nomMonstre,
                $auContact ? 'corps_a_corps' : 'distance',
            );
        }

        return $this->resoudreAttaqueMonstre(
            $groupe, $instance, $cible, $desAttaque, $acteur, $nomMonstre,
            $auContact ? 'corps_a_corps' : 'distance',
            tourelle: $tourelle,
        );
    }

    /**
     * Alliés que les monstres peuvent viser : actifs et posés sur la carte.
     *
     * ⚠ Ils ne l'étaient JAMAIS jusqu'au 2026-10-04 (`phaseAllies()` : « le
     * ciblage des alliés PAR les monstres est hors périmètre v1 ») — un allié
     * frappait sans jamais être frappé. Le livret les met dans l'équipe des
     * héros (« Heroes and allies make up the Challenger team », Against the
     * Ogre Horde p. 12), et René l'a demandé.
     *
     * @return \Illuminate\Support\Collection<int, GroupeMercenaire>
     */
    private function alliesCiblables(?Quete $quete): \Illuminate\Support\Collection
    {
        if ($quete === null) {
            return collect();
        }

        $ombre = app(MoteurOmbre::class);

        return GroupeMercenaire::where('groupe_id', $quete->groupe_id)
            ->where('etat', 'actif')
            ->whereNotNull('position_x')
            ->with('mercenaire')
            ->orderBy('id')
            ->get()
            // VOILE D'OMBRE : un allié qui s'y tient « may not be attacked » —
            // même filtre que `MoteurSorts::estInattaquable()` pour un héros.
            ->reject(fn (GroupeMercenaire $a) => $ombre->contient($quete, (int) $a->position_x, (int) $a->position_y))
            ->values();
    }

    /**
     * Un monstre frappe un ALLIÉ (2026-10-04). Le moteur seul, comme contre un
     * héros, mais sans les talents qui n'appartiennent qu'aux héros (Garde
     * tenace, Bannière…) : l'allié se défend avec SES dés, aux boucliers
     * BLANCS comme un héros — errata 2021, confirmé par Hasbro (« Allies may
     * defend like any other Hero »). À 0 PV, il est vaincu et quitte la carte.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /**
     * Un coup qui part d'une case DIAGONALE à sa cible — seul un monstre `attaque_diagonale` (l'Assassin) le peut. Le
     * moteur le décide et le publie (`diagonale`), le fil et la table le disent : le contact est orthogonal partout
     * ailleurs, un coup venu du coin sans explication se lit comme un bug (partie réelle, 2026-11-06).
     */
    private static function enDiagonale(?int $ax, ?int $ay, ?int $bx, ?int $by): bool
    {
        // Le contact passe par SON point de passage (`Grille::sontAdjacentes()`, garde-fou `ContactOrthogonalTest`) :
        // au contact en comptant les diagonales, et pas au contact sans elles.
        return $ax !== null && $ay !== null && $bx !== null && $by !== null
            && Grille::sontAdjacentes($ax, $ay, $bx, $by, true)
            && ! Grille::sontAdjacentes($ax, $ay, $bx, $by);
    }

    private function resoudreAttaqueMonstreSurAllie(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        GroupeMercenaire $allie,
        int $desAttaque,
        array $acteur,
        string $nomMonstre,
        string $portee = 'corps_a_corps',
    ): array {
        $stats = $allie->mercenaire;

        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: max(0, $desAttaque),
            desDefense: (int) ($stats?->defense ?? 0) + \App\Partie\Classique\CorRenforce::bonus($quete, $allie, 'defense'),
            typeDefenseur: TypeFigurine::Heros,
            pvBodyDefenseur: (int) $allie->pv_body,
        );

        $vaincu = $resultat->pvBodyApres === 0;
        // Lu AVANT la mise à jour : un allié vaincu quitte la carte, sa case devient `null`.
        $diagonale = self::enDiagonale($instance->position_x, $instance->position_y, $allie->position_x, $allie->position_y);
        $allie->update([
            'pv_body' => $resultat->pvBodyApres,
            'etat' => $vaincu ? 'vaincu' : 'actif',
            // Un allié vaincu QUITTE la carte : sa case se libère, comme celle
            // d'un monstre vaincu. Un héros tombé, lui, occupe la sienne.
            'position_x' => $vaincu ? null : $allie->position_x,
            'position_y' => $vaincu ? null : $allie->position_y,
        ]);

        $payload = [
            'type' => 'attaque_monstre',
            'id' => $instance->id,
            'instance_id' => $instance->id,
            'monstre' => $nomMonstre,
            'portee' => $portee,
            ...($diagonale ? ['diagonale' => true] : []),
            'cible' => [
                'type' => 'allie',
                'allie_id' => (int) $allie->id,
                'mercenaire_id' => (int) $allie->mercenaire_id,
                'nom' => (string) ($stats?->nom ?? 'Allié'),
            ],
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $resultat->degats,
            'pv_body_apres' => $resultat->pvBodyApres,
            'allie_vaincu' => $vaincu,
            ...$resultat->pourJournal(),
        ];

        // Fangwarden Armlet : « If the Raptor is defeated, the armlet's power
        // goes dormant » — un effet automatique que rien n'annonce est
        // injouable, donc la dormance voyage dans le payload du coup fatal.
        $dormance = $vaincu ? app(AlliesInvoques::class)->allieVaincu($allie) : null;

        if ($dormance !== null) {
            $payload['objet_dormant'] = $dormance;
        }

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        // MISSION « SECOURIR » (chantier 3b, 2026-10-04) — Gothar, Frozen
        // Horror p. 19 : si le héros qui l'escorte meurt, il est « capturé »
        // automatiquement. Généralisé : le captif désigné de CETTE quête
        // (quelle que soit sa cause de mort — ici un coup de monstre, les
        // sorts de Dread visent encore les seuls héros) FAIT ÉCHOUER la
        // quête sur-le-champ, exactement comme un TPK — jamais un échec
        // silencieux découvert seulement au vote de sortie.
        if ($vaincu) {
            // ⚠ L'OBJET `$quete` REÇU EN PARAMÈTRE, jamais `$instance->quete`
            // (une relation rechargerait une AUTRE instance du modèle) :
            // `echouerQuete()` mute `$quete->etat` en mémoire, et c'est CE
            // MÊME objet que `phaseMonstres()`/`ouvrirNouveauTour()`
            // continuent de lire juste après — une seconde instance resterait
            // bloquée sur `'en_cours'` et `verdictDeChute()` tenterait un
            // snapshot sur un groupe qui n'a déjà plus de quête courante
            // (trouvé en test : `RuntimeException: Snapshot impossible`).
            $this->echouerSiCaptifPerdu($groupe, $quete, $allie);
        }

        return $payload;
    }

    /**
     * LE CAPTIF CACHÉ (lot E2, *Spirit Queen's Torment* q. 5 : « If Udren is killed before the special action to search for the
     * Orc ally is taken, the heroes fail the quest! ») : sa figure est tombée avant qu'on l'identifie — même verdict que le
     * captif allié qui tombe, sous la même condition de l'auteur (`captif.echec_si_mort`).
     */
    private function echouerSiCaptifCacheTombe(Groupe $groupe, Quete $quete): void
    {
        $escorte = app(\App\Partie\Classique\Escorte::class);
        if ($quete->estConstruite() && $quete->fresh()?->etat === 'en_cours' && $escorte->echoueSiMort($quete) && $escorte->cacheeTombee($quete)) {
            $this->echouerQuete($groupe, $quete, 'captif_perdu');
        }
    }

    /**
     * L'allié qui vient de tomber est-il LE captif de cette quête (mission
     * « secourir ») ? Alors la quête échoue immédiatement — même verdict
     * qu'un TPK, même point de passage (`Quete::objectifAccompli()` ne
     * l'aurait jamais vu, un allié vaincu étant simplement retiré du groupe).
     */
    private function echouerSiCaptifPerdu(Groupe $groupe, ?Quete $quete, GroupeMercenaire $allie): void
    {
        if ($quete === null || $quete->etat !== 'en_cours'
            || (int) ($quete->captif_mercenaire_id ?? 0) !== (int) $allie->id) {
            return;
        }
        // MODE CLASSIQUE (lot E1) : l'auteur décide (`captif.echec_si_mort`) — Sir Ragnar mort retire la récompense, Udren
        // morte fait perdre la quête. `Classique\Escorte::echoueSiMort()`.
        if ($quete->estConstruite() && ! app(\App\Partie\Classique\Escorte::class)->echoueSiMort($quete)) {
            return;
        }

        $this->echouerQuete($groupe, $quete, 'captif_perdu');
    }

    /**
     * Créneau de tour consommé par un type d'option (doc 03 §28) :
     *  - `mouvement` : se déplacer, franchir une fosse ;
     *  - `tour` : actions qui sacrifient le tour entier (concentration, terminer
     *    le tour) ;
     *  - `interaction` : gestes GRATUITS, ni déplacement ni action (ouvrir une
     *    porte, libérer un captif — 2026-10-15 —, jeter, objet libre…) ;
     *  - `action` : tout le reste (attaque, jet/fouille, sort, parchemin,
     *    désamorçage, relever un compagnon — « une action, pas tout le tour »,
     *    René 2026-10-09).
     *
     * PUBLIC et STATIQUE depuis le 2026-09-18 (contrat « creneau » — chaque
     * option dit ce qu'elle coûte) : `MenuMoteur` l'appelle pour publier
     * `creneau` sur CHAQUE option qu'il émet, au lieu de laisser le client
     * reconstruire la même règle en JS. C'est CE miroir
     * (`ActionTab.creneauConsomme()`) qui a menti trois fois — `actionner_levier`
     * s'y croyait gratuit après que le serveur lui eut donné un prix
     * (2026-08-24), `objet_libre` y manquait tout à fait, et l'attaque y
     * ignorait le bonus d'héroïsme. Un SEUL point de passage supprime la
     * cause : ni `MenuMoteur` ni le front ne recopient cette table, ils la
     * LISENT ici. Pure fonction de `$type` (aucun `$this`) : statique de bon
     * droit, appelable sans construire tout `ResolveurTour` et son cortège de
     * dépendances pour une seule correspondance de chaînes.
     */
    /**
     * Le créneau d'une OPTION — son type (`creneauOption()`), sauf UNE exception qui se lit sur l'option elle-même :
     * s'écarter d'un bloc de pierre APRÈS s'être relevé (`parametres.apres_chute`, 2026-11-07) ne coûte rien. Le livret
     * fait de ce choix la fin du tour du héros qui déclenche le bloc ; celui qui était tombé l'a déjà perdu, ce tour-là,
     * et ne doit pas en perdre un second pour sortir de la pierre. Lu par le menu ET par le résolveur.
     *
     * @param  array<string, mixed>  $option
     */
    public static function creneauDeLOption(array $option): string
    {
        if (($option['type'] ?? null) === 's_ecarter_du_bloc' && ! empty($option['parametres']['apres_chute'])) {
            return 'interaction';
        }

        return self::creneauOption((string) ($option['type'] ?? ''));
    }

    public static function creneauOption(string $type): string
    {
        return match ($type) {
            // `saut_sables` : franchir les sables mouvants fait partie du MOUVEMENT, comme sauter une fosse.
            // `sortie_fosse` : se hisser hors du trou EST le déplacement du tour (Fosse longue, p. 6).
            // `entree_donjon` : le héros hors plateau franchit la porte d'entrée — un pas de son déplacement (mode classique).
            // `saut_contrebas` : sauter de la galerie dans la salle en contrebas (G0052 q. 9 C) — le mouvement du tour.
            // `passage_d_un_pas` : le passage secret d'un pas (First Light q. 8 D) — un pas du mouvement.
            'deplacement', 'franchissement', 'saut_sables', 'sortie_fosse', 'descente_fosse', 'entree_donjon', 'saut_contrebas', 'passage_d_un_pas' => 'mouvement',
            // Ouvrir une porte / actionner un levier = interaction LIBRE (E2) :
            // ne consomme ni le déplacement ni l'action — on s'arrête devant la
            // porte, on l'ouvre, puis on continue son mouvement s'il reste des points.
            // Proposer de rentrer ne coûte rien : le donjon est déjà nettoyé.
            // Activer un Style Élémentaire ne coûte aucun créneau : « Activate
            // this technique on your turn », pas « as an action » — et Vague
            // Montante n'aurait aucun sens si elle mangeait l'action qu'elle
            // sert justement à encadrer.
            // `objet_libre` : les deux objets de matériel dont la carte dit
            // elle-même qu'ils ne coûtent pas l'action — chausse-trappes (« Use
            // anytime on your turn, no action required ») et bombe fumigène
            // (« Use this item anytime during your movement »). L'eau bénite,
            // elle, est un `objet` tout court : « instead of attacking ».
            // ⚠ `actionner_levier` a QUITTÉ cette liste le 2026-08-24 : il
            // demande désormais un jet de Body, et un jet retentable qui ne
            // coûterait rien se relancerait à l'infini dans le même tour. Il
            // retombe donc sur le créneau d'ACTION par défaut — on ne force plus
            // une herse en passant.
            // `jeter` REJOINT cette liste le 2026-09-17 (révision René :
            // « jeter des items ne prend pas d'action, permettant d'en jeter
            // plusieurs dans le même tour »). ⚠ La leçon d'`actionner_levier`
            // ci-dessus NE S'APPLIQUE PAS : un jet retentable SANS COÛT tourne
            // en boucle parce que rien ne le consomme, alors que jeter RETIRE
            // une pièce du sac à chaque geste — la suite est FINIE et
            // DÉCROISSANTE, se répéter est le but voulu, pas la faille que le
            // levier avait ouverte.
            // `oracle_salle` REJOINT cette liste (lot First Light C) : NOTRE
            // arbitrage — demander à l'Oracle de révéler une salle derrière
            // une porte fermée, sans l'ouvrir, est la même interaction LIBRE
            // qu'ouvrir cette même porte à la main, pas une action dépensée.
            // `desarmer_embrasement` (Magic Reference Chart, Wizards of Morcar,
            // 2026-10-08) : « discards a Tempest spell or any Water Spell » —
            // défausser est gratuit, comme `jeter` juste à côté.
            // `liberer_captif` REJOINT cette liste le 2026-10-15 (René) : libérer un captif est
            // GRATUIT, ni le déplacement ni l'action — aucun livret ne lui impose de coût
            // (*The Frozen Horror* p. 19, *The Mage of the Mirror* p. 4). Avant, il sacrifiait le
            // tour entier (`tour`), traitement qui n'avait jamais été tranché pour lui.
            // `lacher_souris` (The Crypt of Perpetual Darkness, chantier EXT-CRYPTE, 2026-10-23) : la même interaction
            // LIBRE que la Bénédiction de l'Oracle — regarder derrière une porte close sans l'ouvrir ; ce qu'elle coûte,
            // c'est une charge de la souris, pas un créneau.
            'ouvrir_porte', 'oracle_salle', 'lacher_souris', 'sortie', 'retraite', 'style', 'objet_libre', 'jeter',
            // `defausse_sables` : abandonner un objet aux sables est GRATUIT, comme `jeter` — c'est le DERNIER
            // objet (ou la chute faute d'objet) qui clôt le tour, par `$finTourSables`, pas le type.
            // `memoire_parfaite` (magicien, lot B, 2026-10-23) : « récupère un sort épuisé SANS y passer ton tour ni
            // ton action (geste libre) » — aucun créneau n'est marqué, `marquerCreneau()` rend la main tout de suite.
            // `tunnelier` et `fouille_tresor_cache` ne sont PAS listés : ils retombent sur `action`, comme le sort
            // qu'ils reprennent et la fouille qu'ils remplacent.
            // `forcer_porte_condition` (Kellar's Keep, 2026-10-23) : ouvrir une porte à condition est GRATUIT, comme
            // `ouvrir_porte` ; c'est un jet RATÉ qui ferme le tour, par `$finTourPorteForcee`, pas le type.
            'desarmer_embrasement', 'liberer_captif', 'defausse_sables', 'memoire_parfaite', 'forcer_porte_condition', 'forcer_grille' => 'interaction',
            // ANNEAU DE SORT : déclarer le sort gardé ne coûte rien, le tour commence à peine.
            MoteurAnneauDeSort::TYPE => 'interaction',
            // MODE HEROIC (lot H1b) : ramasser les affaires d'un mort — « no action required ».
            'ramasser_depouille' => 'interaction',
            // LA CHARGE (lot K5k) : la prendre ne coûte ni le déplacement ni l'action (« action normale » ensuite, René).
            'prendre_charge' => 'interaction',
            // GLYPHES (lot K6) : « no action required » pour le parchemin ; le livret ne dit rien pour la bûche jetée au feu.
            'detruire_glyphe' => 'interaction',
            // DÉGUISEMENT (lot K6) : « they may surrender their disguise token and disguise (no action required) ».
            'retirer_deguisement' => 'interaction',
            // OFFRES (lot K6) : accepter ne coûte que ce que l'offre dit.
            'offre' => 'interaction',
            // L'INSUBSTANTIALITÉ (lot E2) : un usage pris à son tour ne coûte ni le déplacement ni l'action.
            'insubstantiel' => 'interaction',
            // LE MUR ILLUSOIRE (lot E2) : toucher un mur ne coûte rien.
            'toucher_mur_illusoire' => 'interaction',
            // LE LABYRINTHE (lot E2) : ressortir est le bout du déplacement qui y est entré, sans rien coûter de plus.
            'sortir_labyrinthe' => 'interaction',
            // DEUX CARTES, UNE GARDÉE (lot E2) : le choix appartient à la fouille qui les a tirées.
            'garder_carte' => 'interaction',
            // LES PORTAILS (lot E2) : le passage compte un pas, retiré par le service ; le choix lui-même ne coûte rien de plus.
            'traverser_portail' => 'interaction',
            // La bataille (lot E2, First Light q. 6) : choisir le guerrier est gratuit ; son coup clôt le tour (`FinDeTourForcee`).
            'bataille_diriger' => 'interaction',
            // La répartition du dé de la planque appartient à l'action qui l'a lancé (lot E2).
            'repartir_planque' => 'interaction',
            // « they instead knock on it (no action required) » (F6646 q. 3).
            'frapper_porte' => 'interaction',
            // « immediate access to the Underground Market » (F6646 q. 2 G) : acheter et vendre en quête sont des gestes libres.
            'ouvrir_etal', 'fermer_etal', 'acheter_etal', 'vendre_etal' => 'interaction',
            // TROPHÉES D'ARÈNE (lot T4) : « no action required » pour ramasser, et l'usage n'en demande pas davantage —
            // boire la potion d'une tuile ou défausser une tuile pour l'élan ne coûte aucun créneau.
            'trophee_potion', 'trophee_elan' => 'interaction',
            // Pousser par le vent (lot H des restes) : la suite du mouvement, pas une action — elle ne consomme aucun créneau.
            'pousser_vent' => 'interaction',
            // `s_ecarter_du_bloc` REJOINT cette liste le 2026-09-24 : le seul
            // choix qu'un héros debout sur un bloc de pierre tombé peut encore
            // faire, et le livret dit que ce choix FERME son tour (p. 14) —
            // exactement comme se concentrer.
            // `liberer_captif` avait REJOINT cette liste (chantier 3b, 2026-10-04) ; il l'a
            // QUITTÉE le 2026-10-15 pour `interaction` (René : gratuit) — voir plus haut.
            // `relever` QUITTE cette liste le 2026-10-09 (décision de René,
            // verdict Morcar) : relever un compagnon consomme le créneau
            // d'ACTION. Le héros peut encore se déplacer avant ou après ; s'il a
            // entamé son mouvement, l'action lui confisque le reste
            // (`marquerCreneau()`, annoncé par `perd_deplacement`). Avant, il
            // sacrifiait le tour entier pour une seule relève.
            // `sortie_sables` : « This ends the hero's turn. » — se hisser hors des sables clôt le tour.
            // `manoeuvre_attaque` (arène, lot T5) : la frappe à 2 dés EST toute la manœuvre — elle la referme.
            'concentration', 'attente', 's_ecarter_du_bloc', 'sortie_sables', \App\Partie\Arene\ManoeuvreSolo::TYPE_ATTAQUE => 'tour',
            default => 'action',
        };
    }

    /**
     * Cases de déplacement que PERD un héros qui agit maintenant — la règle du
     * plateau (« on se déplace PUIS on agit, ou on agit PUIS on se déplace, jamais
     * les trois », 2026-08-07), que René garde le 2026-10-09 « mais l'annonce ».
     *
     * Fonction pure de deux valeurs LUES sur l'état : `$restant`
     * (`deplacement_restant`, NULL tant qu'aucun pas n'a été résolu) et le drapeau
     * de Vague montante. `marquerCreneau()` l'APPLIQUE ; `MenuMoteur` la PUBLIE sur
     * chaque option d'action (`perd_deplacement`). Un seul calcul, deux lecteurs :
     * « entamé » ne se recopie pas.
     *
     * ⚠ « Entamé » se lit sur le reliquat lui-même, PAS sur une comparaison au total
     * du jet (`deplacement_tour`) : le tour s'ouvre avec `total × multiplicateur +
     * bonus` (Vent Véloce, Potion de dextérité), et cette comparaison ratait le
     * héros doublé qui avait fait un pas.
     */
    public static function casesPerduesParAction(?int $restant, bool $deplacementScinde): int
    {
        if ($restant === null || $deplacementScinde) {
            return 0;
        }

        return max(0, $restant);
    }

    /**
     * LA SECONDE FRAPPE EN ATTENTE (décision de René, 2026-10-22) — UN SEUL prédicat.
     *
     * Vrai quand le héros a frappé ce tour (`a_agi`), n'a pas fini son tour (`a_joue` faux) et
     * a encore sa seconde frappe armée (`attaque_supplementaire`), QUELLE QUE SOIT SA SOURCE :
     * Potion d'héroïsme, rage, Ambidextrie, Sang qui bout, Fléau des Orques. Une seule règle, un
     * seul point de passage : `MenuMoteur` l'utilise pour offrir l'attaque bonus et publier
     * `perd_attaque_supplementaire` sur chaque option de mouvement ; `resoudre()` l'utilise pour
     * accepter la frappe bonus et pour faire perdre la frappe au déplacement.
     */
    public static function secondeFrappeEnAttente(?EtatPersonnageQuete $etat): bool
    {
        return $etat !== null
            && (bool) $etat->a_agi
            && ! (bool) $etat->a_joue
            && (bool) $etat->attaque_supplementaire;
    }

    /**
     * QUELLE option peut être la SECONDE FRAPPE (2026-10-22) — UN prédicat, lu par `resoudre()`
     * (`$bonusHeroisme`) et par le menu, qui n'offre une attaque bonus que de ces options-là.
     *
     * Seule une option `attaque` est une frappe à l'arme : l'arme, la Furie, le poing nu. Une frappe
     * balayée (*Frénésie sanguinaire*, *Œil du Cyclone*), un rayon (*Esprit ardent*) ou un Brasier
     * (*Toucher du Brasier*) sont D'AUTRES actions. ARBITRAGE PRUDENT, pas une lecture certaine de la
     * carte : « Drink this potion before you attack to make two weapon attacks instead of one » ne dit
     * pas si une frappe balayée compte comme « weapon attack ». On ne l'ouvre donc pas en seconde frappe :
     * le résolveur les refuse (« Tu as déjà agi ce tour. ») et le menu ne les offre pas.
     */
    public static function estSecondeFrappe(array $option): bool
    {
        return ($option['type'] ?? null) === 'attaque';
    }

    /**
     * Un déplacement résolu alors que la seconde frappe était EN ATTENTE la fait perdre : bouger
     * FAIT PERDRE la seconde frappe (décision de René, 2026-10-22). Appelé UNE fois, par `resoudre()`,
     * après la résolution réussie d'une option `mouvement`, avant `marquerCreneau()`.
     *
     * Dans l'ordre : le drapeau tombe ; la marque de Breuvage s'efface sans bruit (sinon
     * `dissiperBreuvageNonUtilise()` redirait la même gorgée en fin de tour) ; le fil annonce la
     * perte au moment du geste (`attaque_supplementaire_perdue`, rendu par `TamponAnnonces`).
     */
    private function perdreSecondeFrappeParDeplacement(Groupe $groupe, EtatPersonnageQuete $etat, Personnage $personnage): void
    {
        $etat->update(['attaque_supplementaire' => false]);
        app(MoteurPotions::class)->oublierBreuvage($etat);

        app(TamponAnnonces::class)->annoncer($groupe, [
            'type' => 'attaque_supplementaire_perdue',
            'personnage_id' => (int) $personnage->id,
            'personnage' => $personnage->nom,
            'texte' => "{$personnage->nom} se déplace : son attaque supplémentaire est perdue.",
        ], ['type' => 'personnage', 'id' => (int) $personnage->id, 'nom' => $personnage->nom]);
    }

    /**
     * Consomme le créneau et marque le tour terminé (a_joue) seulement quand les
     * DEUX créneaux sont faits, ou immédiatement pour une action terminante.
     *
     * Déplacement FRACTIONNÉ (E1) : le créneau « mouvement » est géré par
     * resoudreDeplacement (a_deplace/deplacement_restant selon les points laissés).
     * Une ACTION jouée APRÈS un déplacement entamé CONFISQUE le reliquat
     * (`casesPerduesParAction()`) ; avant tout pas, elle ne touche pas au déplacement.
     * Une INTERACTION libre (porte, levier) ne consomme aucun créneau.
     */
    private function marquerCreneau(EtatPersonnageQuete $etat, string $creneau, bool $bonusReserveArcanique = false, bool $bonusHeroisme = false): void
    {
        if ($creneau === 'interaction') {
            return; // ouvrir une porte / actionner un levier : libre, aucun créneau
        }

        if ($creneau === 'tour') {
            // ARRÊT DU TEMPS : le tour ne s'achève pas, il RECOMMENCE. Le
            // drapeau se consomme ici plutôt qu'au lancement du sort, parce que
            // la carte dit « another turn immediately AFTER their current turn »
            // — et parce que cela vaut aussi bien pour le lanceur que pour le
            // héros qu'il a choisi, sans toucher à la file d'initiative.
            //
            // ⚠ On sort AVANT l'expiration des buffs `ce_tour` : le tour
            // continue, donc ils ne doivent pas tomber. Les rejetons ne rongent
            // pas non plus — la fin de tour n'a pas eu lieu.
            if ($etat->tour_supplementaire) {
                $etat->tour_supplementaire = false;
                $etat->a_agi = false;
                $etat->a_deplace = false;
                $etat->deplacement_tour = null;
                $etat->deplacement_restant = null; // relancé au prochain déplacement
                $etat->save();

                return;
            }

            // Fin de tour EXPLICITE (« Terminer le tour », concentration).
            // Une gorgée de Potion d'héroïsme non suivie d'une frappe se dissipe ici, et le
            // fil le dit (2026-10-17) — avant que le tour ne soit clos.
            app(MoteurPotions::class)->dissiperBreuvageNonUtilise($etat);
            $etat->a_joue = true;

            // « Remove the tile from the board if a creature ends their turn on
            // it » — un héros est une créature comme une autre, y compris quand
            // c'est lui qui a semé les chausse-trappes.
            if ($etat->quete !== null) {
                $this->retirerChausseTrappeSous($etat->quete, $etat->position_x, $etat->position_y);
            }

            // Traverser la Pierre : « danger de rester bloqué dans la roche »
            // — le contrôle vient AVANT l'expiration du buff, sinon le héros
            // aurait déjà cessé de traverser au moment où on le juge.
            $this->verifierRocheMortelle($etat);

            // `ce_tour` s'arrête ICI, et pas au round : le héros décide seul de
            // la fin de son tour, donc un effet « ce tour » n'atteint jamais la
            // phase des monstres — c'est ce qui le distingue de `prochain_tour`.
            if ($etat->personnage !== null) {
                $this->sorts->expirerBuffs($etat->personnage, DureeEffet::CE_TOUR);

                // TERROR (Magrian) : « for the remainder of that hero's turn » — la Terreur posée pour CE héros tombe avec
                // son tour, comme le `ce_tour` ci-dessus (une Terreur ne survit jamais à la phase des monstres).
                if ($etat->quete !== null) {
                    $this->sorts->leverTerreurs($etat->quete, $etat->personnage);
                }

                // Le venin couvrait CE tour (« ends at the end of their next turn ») : il
                // tombe maintenant, pas après la phase des monstres.
                $this->dread->expirerALaFinDuTourDeLaVictime($etat->personnage);
            }

            // Rejetons accrochés : « 1 Body Point automatique et indéfendable à
            // chaque fin de tour, cumulable ». Aucun jet, ni d'attaque ni de
            // défense — c'est le seul dégât du jeu qui ne passe par aucun dé.
            $this->rongerParRejetons($etat);
            $this->saignerParConditions($etat);

            // Chambre forte de glace (doc 18 §4) : même rythme, source
            // DISTINCTE — voir `saignerParTerrain()`.
            $this->saignerParTerrain($etat);
        } elseif ($creneau === 'action') {
            if ($bonusReserveArcanique) {
                // Réserve arcanique (nœud magicien) : ce sort consomme le
                // BONUS, pas le créneau action normal (déjà pris ce tour).
                $etat->bonus_sort_utilise = true;
            } elseif ($bonusHeroisme) {
                // Potion d'héroïsme : cette attaque consomme le bonus, pas le
                // créneau — le héros a bien frappé deux fois ce tour.
                $etat->attaque_supplementaire = false;
            } else {
                $etat->a_agi = true;

                // Règle du plateau (décision de René, 2026-08-07) : on se déplace
                // PUIS on agit, ou on agit PUIS on se déplace — jamais les trois.
                // Agir après avoir COMMENCÉ à bouger sacrifie donc le reste de
                // l'allonce. On n'intercale plus : fouiller au milieu de son
                // mouvement puis repartir n'est plus possible.
                //
                // ⚠ La condition porte sur « avoir déjà bougé », pas sur
                // `a_deplace` (posé seulement quand l'allonce est ÉPUISÉE) :
                // c'est `deplacement_restant`, posé par le premier pas résolu,
                // qui signale un mouvement entamé. Agir sans avoir bougé laisse
                // au contraire le déplacement entier. Même formule que celle que
                // le menu publie (`perd_deplacement`) : `casesPerduesParAction()`.
                // VAGUE MONTANTE (Moine, Style de l'Eau) — « split your total
                // movement roll before and after your action » : la technique
                // lève exactement cette confiscation, et rien d'autre.
                $perdues = self::casesPerduesParAction(
                    $etat->deplacement_restant,
                    $this->styles->estActiveCeTour($etat, 'deplacement_scinde'),
                );

                if ($perdues > 0) {
                    $etat->deplacement_restant = 0;
                    $etat->a_deplace = true;
                }
            }
        }
        // 'mouvement' : a_deplace / deplacement_restant déjà posés par resoudreDeplacement.
        // 'manoeuvre' (combattant seul, lettre du livret 2026-11-12) : aucun créneau. La main est rendue par
        // `ManoeuvreSolo::fermer()` ; `a_joue` reste ce qu'il était — une manœuvre ne consomme pas l'activation.

        // Le tour ne se termine QUE sur décision du joueur (créneau 'tour') : plus
        // de fin automatique quand les deux créneaux sont pris — le héros garde la
        // main (boire une potion, terminer quand il le décide).

        $etat->save();
    }

    /**
     * Index de la salle (carte.grille.salles) contenant la case (x, y), ou null
     * si la case n'appartient à aucune salle (couloir).
     */
    /**
     * Héros présents dans la MÊME SALLE que le fouilleur — matière du *Défi du
     * chevalier*. Le fouilleur y figure : c'est `MoteurReactions` qui l'écarte,
     * lui seul sachant à qui la réaction s'adresse.
     *
     * Hors salle (couloir), la liste est vide : « in the same ROOM as you » ne
     * s'étend pas à un corridor, où l'errant surgirait de toute façon au contact.
     *
     * @return Collection<int, EtatPersonnageQuete>
     */
    private function herosDeLaSalle(Quete $quete, EtatPersonnageQuete $etat, Personnage $fouilleur): Collection
    {
        $salle = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);

        if ($salle === null) {
            return new Collection;
        }

        return $quete->etatsPersonnages()
            ->with('personnage')
            ->get()
            ->filter(fn (EtatPersonnageQuete $e) => $e->position_x !== null
                && $this->salleA($quete, (int) $e->position_x, (int) $e->position_y) === $salle);
    }

    private function salleA(Quete $quete, int $x, int $y): ?int
    {
        foreach ((array) data_get($quete->carte?->grille, 'salles', []) as $i => $s) {
            if ($x >= (int) $s['x'] && $x < (int) $s['x'] + (int) $s['largeur']
                && $y >= (int) $s['y'] && $y < (int) $s['y'] + (int) $s['hauteur']) {
                return (int) $i;
            }
        }

        return null;
    }

    /**
     * Si le héros vient d'entrer dans une salle JAMAIS explorée, la marque vue
     * et déclenche la description de la salle par le MJ (narration). Best-effort,
     * sans incidence mécanique. Filet de sécurité pour une salle atteinte SANS
     * passer par une porte qu'on vient d'ouvrir (cf. resoudreOuvrirPorte, qui
     * révèle désormais dès l'ouverture — comme au plateau) : sans effet si la
     * salle est déjà révélée (revelerSalle est idempotent).
     */
    private function decouvrirSalle(Groupe $groupe, Quete $quete, EtatPersonnageQuete $etat, ?Personnage $decouvreur = null): void
    {
        if ($etat->tombe || $etat->position_x === null) {
            return;
        }

        $salle = $this->salleA($quete, (int) $etat->position_x, (int) $etat->position_y);

        if ($salle === null) {
            return; // couloir : rien à décrire
        }

        $this->revelerSalle($groupe, $quete, $salle, $decouvreur);
    }

    /**
     * Salle(s) directement adjacente(s) à une porte — les deux cases qu'elle
     * sépare (Grille::casesPorte). Sert à révéler la salle DÈS L'OUVERTURE de
     * la porte (resoudreOuvrirPorte), comme au plateau : on voit le contenu
     * avant même d'y entrer, sans attendre le pas suivant.
     *
     * @param  array{x: int, y: int, cote?: string}  $porte
     * @return list<int>
     */
    /**
     * « Quitter le donjon » — le donjon nettoyé, un héros PROPOSE de rentrer.
     *
     * La quête ne se termine plus d'elle-même à la mort du dernier monstre :
     * sans cette fenêtre, un groupe qui achevait le dernier garde perdait tout
     * ce qu'il n'avait pas encore fouillé — coffre à artefact et portes
     * secrètes compris, alors que rien n'oblige à explorer pour gagner.
     *
     * Le départ passe par un VOTE (décision de René) : personne ne se fait
     * couper sa fouille par un compagnon pressé.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    /**
     * Proposer au groupe de BATTRE EN RETRAITE (René, 2026-08-21).
     *
     * Le vote de sortie ne couvre que « on a fini, on rentre » : il exige
     * l'objectif accompli ou le donjon vidé. Un groupe en train de perdre ne
     * pouvait donc ni gagner ni partir — vécu en campagne réelle avec deux
     * héros à terre et le boss debout, sans autre issue que de tomber
     * entièrement. Celui-ci n'a AUCUNE condition : décrocher doit rester
     * possible au pire moment, c'est-à-dire précisément quand on en a besoin.
     *
     * Le vote porte les trois issues (recommencer / arrêter / continuer) et
     * c'est `VoteGroupe` qui les applique.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreRetraite(Groupe $groupe, array $option, array $acteur): array
    {
        $payload = [
            'type' => 'retraite',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'vote' => app(VoteGroupe::class)->lancerRetraite($groupe, $acteur),
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Raconte la retraite, juste avant qu'elle ne s'applique.
     *
     * Public parce que c'est `VoteGroupe` qui tranche — et appelé AVANT
     * `redemarrerQuete()`/`arreterImmediatement()` : l'un restaure un snapshot,
     * l'autre purge la campagne, et après l'un ou l'autre il n'y a plus de
     * quête courante à laquelle rattacher le récit.
     */
    public function narrerRetraite(Groupe $groupe, string $choix): void
    {
        $this->diffuserRecit($groupe, $this->narration->pourQuete(
            $groupe->queteCourante,
            $choix === 'arreter' ? 'campagne_abandonnee' : 'retraite',
        ));
    }

    /**
     * SORTIE CASE PAR CASE (mode classique, décision de René du 2026-11-13) — le héros qui se tient sur une case de
     * sortie (les marches de l'escalier, ou la case devant la porte de sortie), objectif accompli, QUITTE LE DONJON.
     *
     * Il sort de la quête par le chemin qui existe déjà pour un joueur retiré en pleine quête
     * (`VoteGroupe::detacherJoueur()`) : sa ligne `etat_personnage_quete` est supprimée. Le tour, les monstres et le
     * brouillard se déduisent des héros présents ; un héros sans ligne n'est plus un acteur ni une cible, sans qu'aucun
     * de leurs lecteurs n'ait à connaître un état « sorti ». Le héros, lui, reste dans le groupe.
     *
     * Quand plus aucun héros DEBOUT ne reste dans le donjon, la quête est gagnée : `terminerQuete()`, le point de
     * passage unique. Un héros à terre resté en arrière n'empêche pas la fin — même règle que le vote de sortie, qui
     * ne compte que les héros debout.
     *
     * @param  array<string, mixed>  $option
     * @param  array{type: string, id: int, nom: string}  $acteur
     * @return array<string, mixed>
     */
    /**
     * ENTRER DANS LE DONJON (mode classique, René 2026-11-16 — *Kellar's Keep*, F4543 : « the heroes line up outside the
     * door ») : le héros qui attend hors du plateau se pose sur la case de la porte d'entrée. Ce pas coûte
     * `MenuMoteur::COUT_ENTREE_DONJON` case de son déplacement du tour, payée par le point de passage des points de
     * déplacement (`pointsDeplacement()`, comme un saut de fosse) ; le reste de ses points reste à jouer depuis cette
     * case. Mêmes refus que le menu : déjà sur le plateau, case occupée, pas assez de déplacement.
     *
     * @return array<string, mixed>
     */
    private function resoudreEntreeDonjon(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $case = $quete->caseDEntree();

        if ($etat === null || $case === null || ! $etat->horsPlateau()) {
            throw ValidationException::withMessages(['option_id' => 'Ce héros est déjà dans le donjon.']);
        }
        if ($etat->a_deplace) {
            throw ValidationException::withMessages(['option_id' => 'Le déplacement de ce tour est déjà joué.']);
        }
        if (FabriqueGrille::pour($quete, exceptPersonnageId: (int) $personnage->id)->estOccupeeParFigure($case['x'], $case['y'])) {
            throw ValidationException::withMessages(['option_id' => 'Quelqu\'un se tient sur le seuil : la porte d\'entrée est bouchée.']);
        }

        $totalTour = (int) ($etat->deplacement_tour ?? $quete->groupe->socleDeDeplacement($personnage)['base']);
        ['restant' => $restant] = $this->pointsDeplacement($personnage, $etat, $totalTour);

        if ($restant < MenuMoteur::COUT_ENTREE_DONJON) {
            throw ValidationException::withMessages(['option_id' => 'Pas assez de déplacement pour franchir la porte d\'entrée.']);
        }

        $restantApres = $restant - MenuMoteur::COUT_ENTREE_DONJON;
        $etat->update([
            'position_x' => $case['x'], 'position_y' => $case['y'],
            'deplacement_restant' => $restantApres,
            'a_deplace' => $restantApres <= 0,
        ]);

        $payload = [
            'type' => 'entree_donjon',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'personnage_id' => $personnage->id,
            'nom' => $personnage->nom,
            'case' => $case,
            'deplacement_restant' => $restantApres,
        ];

        // LES ALLIÉS (lot K6) : ceux de ce héros, restés dehors faute de case, le suivent — la case libre la plus proche de
        // lui (`PoseDesAllies`, le même placement qu'au départ).
        $pose = app(PoseDesAllies::class);
        foreach (GroupeMercenaire::where('groupe_id', $groupe->id)->where('etat', 'actif')->whereNull('position_x')
            ->where('recruteur_personnage_id', $personnage->id)->orderBy('id')->get() as $allie) {
            $place = $pose->caseLibrePresDuRecruteur($quete->fresh(), $allie);
            if ($place !== null) {
                $allie->update(['position_x' => $place['x'], 'position_y' => $place['y']]);
            }
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * RAMASSER LES AFFAIRES D'UN MORT (mode Heroic, lot H1b) — « no action required » : geste LIBRE (créneau
     * `interaction`). Toutes les pièces qui peuvent quitter le mort passent au sac du héros (`DonObjet::transferer()`,
     * améliorations de Forge comprises ; une pièce maudite portée reste sur lui, `Equipement::retirable()`), son or passe
     * par `Bourses`. Le sac peut déborder, comme un butin de quête : refuser le ramassage perdrait les objets. Revalide
     * ce que le menu a offert : les affaires sont au sol, dans la salle ou le couloir du héros.
     *
     * @return array<string, mixed>
     */
    private function resoudreRamasserDepouille(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $mortId = (int) data_get($option, 'parametres.personnage_id', 0);
        $depouille = collect($quete->depouilles())->firstWhere('personnage_id', $mortId);

        if ($etat === null || $etat->tombe || $etat->horsPlateau() || $depouille === null
            || ! ZoneFouille::de((array) ($quete->carte?->grille ?? []), (int) $etat->position_x, (int) $etat->position_y)
                ->contient($depouille['x'], $depouille['y'])) {
            throw ValidationException::withMessages(['option_id' => 'Ces affaires ne sont pas à portée : il faut être dans la même salle ou le même couloir.']);
        }

        $mort = Personnage::findOrFail($mortId);
        $equipement = app(Equipement::class);
        $objets = [];

        $or = DB::transaction(function () use ($groupe, $quete, $personnage, $mort, $equipement, &$objets, $depouille): int {
            foreach ($mort->inventaire()->with('objet')->get() as $ligne) {
                if ($ligne->objet === null || ! $equipement->retirable($ligne)) {
                    continue;
                }
                $objets[] = (string) $ligne->objet->nom;
                app(DonObjet::class)->transferer($ligne, $personnage, (int) $ligne->quantite);
            }

            $bourses = app(\App\Partie\Bourses::class);
            $or = $bourses->parHeros($groupe) ? $bourses->solde($groupe, $mort) : 0;
            if ($or > 0) {
                $bourses->payer($groupe, $or, $mort);
                $bourses->verser($groupe, $or, $personnage);
            }

            $quete->poserDepouille($depouille, garder: false);

            return $or;
        });

        $equipement->recalculerCombat($personnage->fresh());

        $payload = [
            'type' => 'depouille_ramassee',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'personnage_id' => $personnage->id,
            'nom' => $personnage->nom,
            'mort' => $depouille['nom'],
            'objets' => $objets,
            'or' => $or,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    private function resoudreSortieEnPersonne(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        // FAUSSE PORTE DE SORTIE (René, 2026-11-16) : « cannot be opened at all » (livret de base). Le héros pousse une
        // porte peinte sur le mur : il reste dans le donjon, son action est dépensée (le créneau de l'option), et la porte
        // est désormais connue de tout le groupe — elle ne sera plus offerte.
        if ($etat !== null && $quete->sortieOfferte($etat) === 'fausse') {
            $index = (int) $quete->fausseSortieSous($etat);
            $porte = (array) ($quete->faussesSorties()[$index]['porte'] ?? []);
            $quete->revelerFausseSortie($index);

            $payload = [
                'type' => 'fausse_sortie',
                'option_id' => $option['id'],
                'libelle' => $option['libelle'] ?? null,
                'personnage_id' => $personnage->id,
                'nom' => $personnage->nom,
                'porte' => $porte,
            ];

            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        if ($etat === null || ! $quete->peutSortirEnPersonne($etat)) {
            throw ValidationException::withMessages([
                'option_id' => $quete->sortieEnPersonne() && ! $quete->sortieDisponible()
                    ? 'Vous n\'avez pas encore accompli ce pourquoi vous êtes venus.'
                    // Le message dit ce qui manque vraiment (lot E4, remarque 1) : une sortie encore cachée, ou une quête qui n'a pas
                    // de case de sortie, n'ont ni « escalier » ni « porte » où se tenir.
                    : match (true) {
                        $quete->sortieCachee() => 'La sortie reste à trouver.',
                        $quete->sortieDuDonjon()['cases'] === [] && ! $quete->estSecondeMoitie() => 'Cette quête n\'a pas de sortie où quitter le donjon.',
                        default => 'Il faut se tenir sur '.$quete->nomDeLaSortie().' pour quitter le donjon.',
                    },
            ]);
        }

        // LE VERROU DE LA SORTIE (René, 2026-11-20) : `Classique\VerrouDeSortie`, le même prédicat que le menu.
        $verrous = app(\App\Partie\Classique\VerrouDeSortie::class);
        $statutSortie = $verrous->statut($quete, $personnage);
        if (in_array($statutSortie, [\App\Partie\Classique\VerrouDeSortie::SCELLEE, \App\Partie\Classique\VerrouDeSortie::SANS_CLE], true)) {
            throw ValidationException::withMessages(['option_id' => 'La porte de sortie est verrouillée.']);
        }
        $jetSortie = null;
        if ($statutSortie !== \App\Partie\Classique\VerrouDeSortie::LIBRE) {
            $jetSortie = $verrous->tenter($quete, $personnage, $this->des);
            if (! $jetSortie['reussi']) {
                // Condition ratée : son tour s'achève (« If the hero fails to open the gate, their turn ends »). Pierre : la
                // porte tient, retentable plus tard — comme une porte de pierre.
                if ($jetSortie['verrou'] === MoteurPortes::VERROU_CONDITION) {
                    $this->finTourPorteForcee = true;
                }
                $payload = [
                    'type' => 'sortie_verrouillee',
                    'option_id' => $option['id'],
                    'libelle' => $option['libelle'] ?? null,
                    'personnage_id' => $personnage->id,
                    'nom' => $personnage->nom,
                    ...$jetSortie,
                ];
                Journal::ajouter($groupe, 'action', $payload, $acteur);

                return $payload;
            }
        }

        // UNE SORTIE À CLÉ, UNE FOIS OUVERTE, LE RESTE (partie d'essai du lot E4, 2026-11-29) : le porteur de la clé l'a ouverte —
        // comme une porte verrouillée ordinaire qu'on ouvre avec sa clé, elle ne se referme pas derrière lui. Sans cela, le
        // héros qui sortait avec la clé enfermait ses compagnons : le dernier ne pouvait plus quitter le donjon.
        if (($verrous->verrou($quete)['type'] ?? null) === MoteurPortes::VERROU_CLE) {
            $verrous->deverrouiller($quete);
        }

        $par = $quete->sortieDuDonjon()['type'];

        // LA CHARGE (lot K5k) : son porteur l'emporte hors du donjon.
        $charge = app(\App\Partie\Classique\Charge::class);
        $charge->sortirAvec($quete, (int) $personnage->id);

        $etat->delete();

        $restants = $quete->etatsPersonnages()->where('tombe', false)->count();

        $payload = [
            'type' => 'sortie_en_personne',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'personnage_id' => $personnage->id,
            'nom' => $personnage->nom,
            // `escalier` ou `porte` : par où il est sorti — l'annonce le dit.
            'par' => $par,
            // Le jet qui lui a ouvert la porte de sortie verrouillée, s'il y en a eu un.
            ...($jetSortie === null ? [] : ['jet' => $jetSortie]),
            'restants' => $restants,
            // Lu par `resoudre()` : le héros n'a plus de ligne d'état, rien ne doit plus y écrire.
            'sorti' => true,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        if ($restants === 0) {
            // LE CAPTIF À ESCORTER (2026-11-20) : constaté maintenant — ramené vivant sur la sortie, ou non. La quête est gagnée
            // dans les deux cas ; seule la récompense en dépend (`FinDeQueteConstruite`).
            app(\App\Partie\Classique\Escorte::class)->constater($quete->refresh());
            // FIN « RAMENER » (lot K5k) : le dernier héros debout est sorti SANS la charge — la quête est perdue, le groupe
            // la rejoue (décision écrite, `Charge`). Sinon, gagnée comme toute sortie. Une quête à CAPTIF n'a pas de charge.
            if (data_get($quete->objectif_construit, 'type') === 'ramener' && is_array(data_get($quete->documentConstruit(), 'charge'))
                && ! $charge->ramenee($quete->refresh())) {
                $this->echouerQuete($groupe, $quete, 'charge_abandonnee');
                $payload['quete'] = ['etat' => 'echouee', 'cause' => 'charge_abandonnee'];
            } else {
                $payload['quete'] = $this->terminerQuete($groupe, $quete);
            }
        }

        return $payload;
    }

    /**
     * QUÊTE DOUBLE (lot K5p) : le héros emprunte le passage — `Quete::peutPasser()` revalidé ici, comme au menu. Le dernier
     * héros debout fait basculer la partie (`QueteDouble::basculer()`) : le résultat porte alors `quete`, et `resoudre()`
     * rend la main sans finir le tour sur la moitié quittée.
     */
    private function resoudrePassageDouble(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, array $acteur): array
    {
        if ($etat === null || ! $quete->peutPasser($etat)) {
            throw ValidationException::withMessages(['option_id' => 'Il faut se tenir sur le passage pour l\'emprunter.']);
        }
        if ($etat->a_agi) {
            throw ValidationException::withMessages(['option_id' => 'Tu as déjà agi ce tour.']);
        }
        $payload = app(\App\Partie\Classique\QueteDouble::class)->passer($groupe, $quete, $personnage, $etat);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** L'INSUBSTANTIALITÉ (lot E2, Spirit Queen q. 14) : un usage de son tour — `Insubstantialite::usagesDuTour()` revalidé ici. */
    private function resoudreInsubstantiel(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\Insubstantialite::class)->prendre($quete, $personnage, $etat, (string) ($option['parametres']['usage'] ?? ''));
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * LES PASSAGES D'UN PAS (mode classique, lot E2 — First Light q. 8 D : « This uses one square of their movement roll ») : le
     * passage revalidé (`Classique\PassagesDUnPas::offerts()`), un pas compté comme l'entrée au donjon, la salle d'arrivée révélée.
     */
    private function resoudrePassageDUnPas(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $passage = $etat === null ? null : collect(app(\App\Partie\Classique\PassagesDUnPas::class)->offerts($quete, $etat))
            ->firstWhere('k', (int) ($option['parametres']['passage'] ?? -1));
        if ($passage === null) {
            throw ValidationException::withMessages(['option_id' => 'Ce passage n\'est pas à prendre d\'ici.']);
        }
        $totalTour = (int) ($etat->deplacement_tour ?? $quete->groupe->socleDeDeplacement($personnage)['base']);
        ['restant' => $restant] = $this->pointsDeplacement($personnage, $etat, $totalTour);
        if ($restant < 1) {
            throw ValidationException::withMessages(['option_id' => 'Plus de déplacement pour prendre le passage.']);
        }
        $restantApres = $restant - 1;
        $etat->update(['position_x' => $passage['vers']['x'], 'position_y' => $passage['vers']['y'],
            'deplacement_restant' => $restantApres, 'a_deplace' => $restantApres <= 0]);
        $this->revelerSalleEn($quete->fresh(), $passage['vers']['x'], $passage['vers']['y'], $personnage);

        // MIROIRS (lot E4) : le franchissement est retenu — la fin « passages » le lit. Un miroir est un passage comme un autre
        // pour ce compte ; seule la fin qui le désigne en dépend.
        $quete->noterFranchissement((int) $passage['k'], (int) $personnage->id);

        $payload = ['type' => 'passage_d_un_pas', 'personnage_id' => (int) $personnage->id, 'nom' => (string) $personnage->nom,
            'de' => $passage['de'], 'vers' => $passage['vers'], 'deplacement_restant' => $restantApres,
            'miroir' => $passage['miroir']];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        // FIN « PASSAGES » (lot E4, Dread Moon q. 9 C : « When all heroes have passed through the Mirror Gates, the quest ends ») :
        // le dernier héros debout qui passe clôt la quête sur-le-champ, sans marche vers l'escalier (le livret ne la demande pas).
        $quete = $quete->fresh();
        if ($quete->objectif() === \App\Models\Quete::OBJECTIF_PASSAGES && $quete->objectifAccompli()) {
            $payload['quete'] = $this->terminerQuete($groupe, $quete);
        }

        return $payload;
    }

    /** LA BATAILLE (lot E2, First Light q. 6) : le geste du héros, revalidé par `Classique\Bataille`, est journalisé ici. */
    private function journaliserBataille(Groupe $groupe, array $payload, array $acteur): array
    {
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * LA BATAILLE (mode classique, lot E2 — First Light q. 6) : une figure d'un camp marche vers une figure de l'autre et la
     * frappe — le coup de la Baguette d'Os et du Monster vs Monster (`frapperEntreMonstres()`), un seul point de passage.
     *
     * @return array<string, mixed>
     */
    public function coupDeBataille(Quete $quete, InstanceMonstre $attaquant, InstanceMonstre $cible): array
    {
        return $this->frapperEntreMonstres($quete, $attaquant, $cible);
    }

    /** LES MARQUEURS FOUILLABLES (lot E2, First Light q. 1) : l'action, revalidée ; les effets de l'auteur se jouent. */
    private function resoudreFouilleMarqueur(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\MarqueursFouillables::class)->fouiller($quete, $personnage, $etat,
            (int) ($option['parametres']['x'] ?? -1), (int) ($option['parametres']['y'] ?? -1));
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LE REPAIRE DES VOLEURS (lot E4, Frozen Horror q. 10 K) : l'objet clé reposé sur sa case, revalidé, revient au héros. */
    private function resoudreReprendreObjet(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\RepaireDesVoleurs::class)->reprendre($quete, $personnage, $etat, (int) ($option['parametres']['k'] ?? -1));
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LES PORTAILS (lot E2, First Light q. 2) : le numéro choisi, revalidé ; la salle d'arrivée se révèle la première fois. */
    private function resoudreTraversePortail(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\Portails::class)->traverser($groupe, $quete, $personnage, $etat, (int) ($option['parametres']['numero'] ?? 0));
        $this->revelerSalleEn($quete, (int) $payload['x'], (int) $payload['y'], $personnage);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** DEUX CARTES, UNE GARDÉE (lot E2, Morcar q. 3 A) : la carte choisie se joue comme une carte de fouille. */
    private function resoudreCarteGardee(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $carte = app(\App\Partie\Classique\CartesAuChoix::class)->garder($quete, $personnage, (int) ($option['parametres']['carte'] ?? -1));
        $payload = $this->appliquerButin($carte, ['type' => 'fouille_tresor', 'option_id' => $option['id'], 'libelle' => $option['libelle'] ?? null],
            $groupe, $quete->fresh(), $personnage, $etat);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LE LABYRINTHE (lot E2, Morcar q. 7) : le dé choisi, revalidé contre le jet en attente ; la salle d'arrivée se révèle. */
    private function resoudreSortieLabyrinthe(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\Labyrinthe::class)->sortir($groupe, $quete, $personnage, $etat, (int) ($option['parametres']['de'] ?? 0));
        $this->revelerSalleEn($quete, (int) $payload['x'], (int) $payload['y'], $personnage);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LE MUR ILLUSOIRE (lot E2, Morcar q. 3 D) : `MursIllusoires::touchables()` revalidé ici ; la salle qu'il cachait se voit. */
    private function resoudreMurIllusoire(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\MursIllusoires::class)->toucher($quete, $personnage, $etat,
            (int) ($option['parametres']['x'] ?? -1), (int) ($option['parametres']['y'] ?? -1));
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LE CAPTIF CACHÉ (lot E2, Spirit Queen q. 5) : `Escorte::rechercheOfferte()` revalidé ici. */
    private function resoudreRechercheCaptif(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\Escorte::class)->chercher($quete, $personnage, $etat);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LE RAPPEL DE LA REINE (lot E2, Spirit Queen q. 14 C) : `RappelDeLaReine::cibles()` revalidé ici. */
    private function resoudreRappelFigure(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\RappelDeLaReine::class)->rappeler($quete, $personnage, $etat, (int) ($option['parametres']['cible_id'] ?? 0));
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** GESTES DE QUÊTE (lot E2, Spirit Queen q. 7 D, 8 B) : l'action de l'auteur — `GestesDeQuete::disponibles()` revalidé ici. */
    private function resoudreGesteDeQuete(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        $choix = $option['parametres']['choix'] ?? null;
        $payload = app(\App\Partie\Classique\GestesDeQuete::class)->faire($quete, $personnage, $etat,
            (int) ($option['parametres']['geste'] ?? -1), $choix === null ? null : (int) $choix);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LES OFFRES (mode classique, lot K6) : le héros accepte une offre — `Reputation::payables()` revalidé ici. */
    private function resoudreOffre(Groupe $groupe, Quete $quete, Personnage $personnage, array $option, array $acteur): array
    {
        $payload = app(\App\Partie\Classique\Reputation::class)->accepter($quete, $personnage, (int) ($option['parametres']['offre'] ?? -1));
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** DÉGUISEMENT (mode classique, lot K6) : le héros rend son jeton. */
    private function resoudreRetirerDeguisement(Groupe $groupe, Personnage $personnage, ?EtatPersonnageQuete $etat, array $acteur): array
    {
        if ($etat === null || ! $etat->deguise) {
            throw ValidationException::withMessages(['option_id' => 'Tu n\'es pas déguisé.']);
        }
        $payload = app(\App\Partie\Classique\Deguisement::class)->retirer($etat, $personnage);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** GLYPHES (mode classique, lot K6) : le héros détruit un glyphe — `Glyphes::destructibles()` revalidé ici, comme au menu. */
    private function resoudreDetruireGlyphe(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        if ($etat === null) {
            throw ValidationException::withMessages(['option_id' => 'Ce glyphe n\'est pas à ta portée.']);
        }
        $payload = app(\App\Partie\Classique\Glyphes::class)->detruire($quete, $etat, $personnage, (string) ($option['parametres']['glyphe'] ?? ''));
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /** LA CHARGE (mode classique, lot K5k) : le héros la prend — `Charge::prenable()` revalidé ici, comme au menu. */
    private function resoudrePrendreCharge(Groupe $groupe, Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, array $acteur): array
    {
        $charge = app(\App\Partie\Classique\Charge::class);
        if ($etat === null || ! $charge->prenable($quete, $etat)) {
            throw ValidationException::withMessages(['option_id' => 'La charge n\'est pas à ta portée.']);
        }
        $payload = $charge->prendre($quete, $personnage);
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    private function resoudreQuitterDonjon(Groupe $groupe, Quete $quete, ?EtatPersonnageQuete $etat, array $option, array $acteur): array
    {
        if (! $quete->sortieDisponible()) {
            throw ValidationException::withMessages([
                'option_id' => 'Vous n\'avez pas encore accompli ce pourquoi vous êtes venus.',
            ]);
        }

        // SALLE DE DÉPART (René, 2026-10-10) : re-validation serveur, miroir de la
        // garde posée dans `MenuMoteur` — même point de passage
        // (`Quete::rassemblementDepart()`). Repli identique sur une carte sans
        // escalier : aucune exigence de position.
        $rassemblement = $quete->rassemblementDepart();

        if (! $rassemblement['rassemble']) {
            throw ValidationException::withMessages([
                'option_id' => $quete->consigneRassemblement($rassemblement)
                    ?? 'Tous les héros debout doivent être dans la salle de départ pour quitter le donjon.',
            ]);
        }

        // Résolu par VoteGroupe, qui appellera terminerQuete() à la majorité.
        $vote = app(VoteGroupe::class)->lancerSortie($groupe, $acteur);

        $payload = [
            'type' => 'sortie',
            'option_id' => $option['id'],
            'libelle' => $option['libelle'] ?? null,
            'vote' => $vote,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Révèle les salles bordant les portes qui viennent d'être OUVERTES.
     *
     * Comme au plateau, ouvrir une porte montre la salle et ses monstres. Cette
     * règle n'était appliquée que sur l'action explicite `ouvrir_porte` : un
     * LEVIER actionné ou un GARDIEN abattu ouvrait la porte en laissant la salle
     * noire et ses monstres dormants — la voie ouverte, rien à voir. Pire, le
     * client ne connaissait pas ces monstres alors que le moteur les compte
     * comme occupant leur case (FabriqueGrille), d'où des déplacements proposés
     * puis refusés.
     *
     * `revelerSalle()` est idempotent : appeler deux fois ne coûte rien.
     *
     * @param  list<array<string, mixed>>  $portes
     */
    /**
     * Ouvre la porte d'index `$index` SANS héros — l'effet de note `ouvrir_porte` (lot K5a), « la porte que seul le
     * maître du jeu ouvre » — et révèle les salles qu'elle borde, comme une ouverture à la main. Rend `false` si la porte
     * n'existe pas ou est déjà ouverte (rien ne se passe). Ne signale PAS `ouverture_porte` : une note n'en déclenche pas
     * une autre.
     */
    /**
     * Révèle la salle qui contient la case, si elle ne l'est pas déjà — pour un héros DÉPOSÉ là sans y marcher (effet de
     * note `teleporter`, lot K5f). La même révélation qu'une entrée (`revelerSalle()`).
     */
    public function revelerSalleEn(Quete $quete, int $x, int $y, ?Personnage $decouvreur = null): void
    {
        $salle = $this->salleA($quete, $x, $y);
        if ($salle !== null) {
            $this->revelerSalle($quete->groupe, $quete, $salle, $decouvreur);
        }
    }

    public function ouvrirPorteParNote(Quete $quete, int $index): bool
    {
        $carte = $quete->carte;
        $porte = $carte === null ? null : data_get($carte->grille, "portes.{$index}");

        if (! is_array($porte) || ($porte['etat'] ?? null) === MoteurPortes::ETAT_OUVERTE) {
            return false;
        }

        $this->portes->ouvrir($quete->groupe, $carte, $index, MoteurPortes::VERROU_NOTE);
        $this->revelerDerriere($quete->groupe, $quete, [$porte]);

        return true;
    }

    private function revelerDerriere(Groupe $groupe, Quete $quete, array $portes): void
    {
        foreach ($portes as $porte) {
            foreach ($this->sallesAdjacentesPorte($quete, $porte) as $salle) {
                $this->revelerSalle($groupe, $quete, $salle);
            }
        }
    }

    private function sallesAdjacentesPorte(Quete $quete, array $porte): array
    {
        [$a, $b] = Grille::casesPorte($porte);

        $salles = [];
        foreach ([$a, $b] as $case) {
            $salle = $this->salleA($quete, $case['x'], $case['y']);
            if ($salle !== null) {
                $salles[] = $salle;
            }
        }

        return array_values(array_unique($salles));
    }

    /**
     * Révèle une salle (index dans carte.grille.salles) si ce n'est pas déjà
     * fait : marque « découverte » (quetes.salles_decouvertes), réveille ses
     * monstres dormants (dormants → actifs visibles, joueront dès la phase des
     * monstres de ce tour), journalise, et déclenche la narration de
     * description. Idempotent — sans effet si la salle est déjà révélée.
     * Appelée à l'entrée en salle (decouvrirSalle) ET, désormais, dès
     * l'ouverture d'une porte y donnant accès (resoudreOuvrirPorte) — comme au
     * plateau, où ouvrir une porte révèle immédiatement le contenu de la
     * salle, avant même d'y mettre les pieds.
     */
    private function revelerSalle(Groupe $groupe, Quete $quete, int $salle, ?Personnage $decouvreur = null): void
    {
        if (in_array($salle, $quete->sallesDecouvertes(), true)) {
            return; // déjà décrite
        }

        // Persisté EN BASE (§2.16) : cet avancement conditionne le brouillard
        // de guerre, donc les cases que la manette juge accessibles. Quand il
        // vivait en cache avec un TTL, sa disparition refermait le brouillard
        // sur des zones explorées et immobilisait tout le groupe.
        $quete->marquerSalleDecouverte($salle);

        // Révélation des monstres de la salle : dormants → actifs visibles
        // (ils joueront dès la phase des monstres de ce tour).
        $s = (array) data_get($quete->carte?->grille, "salles.{$salle}");
        $aReveler = $quete->instancesMonstres()
            ->where('revele', false)
            ->whereBetween('position_x', [(int) $s['x'], (int) $s['x'] + (int) $s['largeur'] - 1])
            ->whereBetween('position_y', [(int) $s['y'], (int) $s['y'] + (int) $s['hauteur'] - 1])
            ->with('monstre')
            ->get()
            // Un Dreadshifter DÉGUISÉ n'est pas un monstre dormant : il est un
            // coffre, et ne se révèle que par l'embuscade (`MoteurEmbuscade`).
            ->reject(fn (InstanceMonstre $i) => MoteurEmbuscade::estDeguise($i))
            // Un DREAD SKULL non plus : il ne se révèle pas à l'ouverture de la porte mais au
            // REGARD d'un héros, et il tire aussitôt (`MoteurTourelle`, `declencherApparition()`).
            ->reject(fn (InstanceMonstre $i) => MoteurTourelle::apparaitALaVue($i))
            ->values();

        // §2.6 — on retient les NOMS de ce qui vient d'apparaître : sans eux, le
        // narrateur ne recevait qu'un « salle découverte » nu et a décrit une
        // salle vide devant trois monstres qui venaient de surgir.
        $nomsReveles = $aReveler
            ->map(fn ($i) => $i->nomAffiche())
            ->filter()
            ->values()
            ->all();

        $reveles = $aReveler->count();

        if ($reveles > 0) {
            $quete->instancesMonstres()->whereIn('id', $aReveler->pluck('id'))->update(['revele' => true]);
        }

        Journal::ajouter($groupe, 'systeme', ['action' => 'salle_decouverte', 'salle' => $salle, 'monstres_reveles' => $reveles]);

        // Ce que la porte vient de DÉVOILER se dit au fil — le boss surtout : Gruulob entrait
        // en scène sans une ligne (verdict Jungle 2026-10-10 §1).
        $this->annoncerMonstresReveles($groupe, $aReveler, $decouvreur);

        // SCÈNE de salle révélée pour l'écran de table (.table.scene) : la bande
        // illustrée de ce que la porte vient de découvrir — créatures et
        // mobilier. Elle est émise ICI et non depuis le résolveur de tour parce
        // que la révélation est un EFFET DE BORD, pas un résultat d'action :
        // c'est le seul endroit qui sait qu'une salle vient à l'instant de
        // basculer (la méthode sort d'entrée de jeu si elle était déjà connue).
        // ⚠ Le CONSTRUCTEUR de scènes reste unique (App\Partie\SceneDeTable) —
        // deux déclencheurs, une seule façon de monter une scène.
        $sceneSalle = app(SceneDeTable::class)->salle($quete, $salle, $aReveler->all());

        // La salle se découvre QUAND le héros arrive au seuil : la scène attend
        // la fin de SA marche (`figure`), sinon elle couvrait la carte pendant
        // qu'il y marchait encore.
        if ($sceneSalle !== null && $decouvreur !== null
            && in_array('heros:'.$decouvreur->id, $this->figuresEnMarche(), true)) {
            $sceneSalle['figure'] = 'heros:'.$decouvreur->id;
        }

        if ($sceneSalle !== null) {
            broadcast(new SceneTableEvent(
                $groupe,
                $sceneSalle,
                (int) Evenement::query()->where('groupe_id', $groupe->id)->max('sequence'),
            ));
        }

        // Verrou B1 : le joueur suivant attend que le narrateur ait « parlé »
        // (la TABLE l'éteint après lecture, POST /table/lecture-terminee).
        broadcast(new MjReflechit($groupe, true));

        // Bascule 2026-08-18 : plus d'appel LLM en cours de partie. La
        // description propre à CETTE salle (pack pré-généré) prime — c'est
        // elle qui rend chaque salle reconnaissable — et ne retombe sur le
        // temps fort générique `salle_decouverte` (pack puis repli scripté)
        // que si le pack n'a pas ENCORE cette salle (job de pré-génération pas
        // encore rendu : cas nominal des premières secondes de la quête, pas
        // une erreur).
        $remplacements = $nomsReveles !== [] ? ['monstre' => implode(', ', $nomsReveles)] : [];

        // Qui franchit le seuil — la salle du pack porte une phrase d'entrée
        // qui le nomme (`{heros}`). ⚠ Il n'y a pas TOUJOURS de découvreur :
        // une porte ouverte par la mort de son gardien n'en a aucun, et
        // `BibliothequeNarration::salle()` sait alors taire cette phrase
        // plutôt que d'afficher un `{heros}` nu (vu en partie le 2026-08-19).
        if ($decouvreur !== null) {
            $remplacements['heros'] = $decouvreur->nom;
        }
        $recit = $this->narration->salle($quete, $salle, $remplacements)
            ?? $this->narration->pourQuete($quete, 'salle_decouverte', $remplacements);

        $this->diffuserRecit($groupe, $recit);
    }

    /**
     * L'apparition des créatures d'une salle qui vient de se dévoiler. Le texte est
     * DÉCIDÉ ici (le boss nommé en tête, « apparaît »), le fil le rend tel quel.
     *
     * @param  Collection<int, InstanceMonstre>  $reveles
     */
    private function annoncerMonstresReveles(Groupe $groupe, Collection $reveles, ?Personnage $decouvreur): void
    {
        if ($reveles->isEmpty()) {
            return;
        }

        $boss = $reveles->filter(fn (InstanceMonstre $i) => in_array($i->monstre?->tier, ['boss', 'sous_boss'], true))
            ->map(fn (InstanceMonstre $i) => $i->nomAffiche())->values()->all();

        $autres = $reveles->reject(fn (InstanceMonstre $i) => in_array($i->monstre?->tier, ['boss', 'sous_boss'], true))
            ->map(fn (InstanceMonstre $i) => $i->nomAffiche())->countBy()
            ->map(fn (int $n, string $nom) => $n > 1 ? "{$n} {$nom}" : $nom)->values()->all();

        $texte = $boss !== []
            ? implode(' et ', $boss).' apparaît'.(count($boss) > 1 ? 'ent' : '').($autres !== [] ? ', entouré de '.implode(', ', $autres) : '').' !'
            : ($decouvreur !== null ? "{$decouvreur->nom} découvre " : 'La salle recèle ').implode(', ', $autres);

        app(TamponAnnonces::class)->annoncer($groupe, [
            'type' => 'monstres_reveles',
            'boss' => $boss,
            'monstres' => $reveles->map(fn (InstanceMonstre $i) => $i->nomAffiche())->values()->all(),
            'texte' => $texte,
        ], $decouvreur === null ? null : ['type' => 'personnage', 'id' => (int) $decouvreur->id, 'nom' => $decouvreur->nom]);
    }

    /**
     * Diffuse un récit déjà résolu (pack de quête ou repli scripté) — reprend
     * telle quelle la diffusion (journal + `NarrationDiffusee`) que
     * construisait l'ancien job `GenererNarration::handle()`.
     *
     * ⚠ `null` : rien à lire (ni pack, ni repli scripté pour cette clé) — on
     * dégèle IMMÉDIATEMENT « MJ réfléchit » plutôt que de laisser le verrou
     * allumé sans narration, exactement le filet que portait le `finally` de
     * l'ancien job.
     *
     * @param  array{cle: string, texte: string, ambiance: string, url: ?string}|null  $recit
     */
    private function diffuserRecit(Groupe $groupe, ?array $recit): void
    {
        if ($recit === null) {
            broadcast(new MjReflechit($groupe, false));

            return;
        }

        $evenement = Journal::ajouter($groupe, 'narration', [
            'texte' => $recit['texte'],
            'ambiance' => $recit['ambiance'],
        ]);

        broadcast(new NarrationDiffusee(
            $groupe,
            $recit['texte'],
            ambiance: $recit['ambiance'],
            queteId: $evenement->quete_id,
            url: $recit['url'],
            sequence: $evenement->sequence,
        ));
    }

    /**
     * Diffuse un bark de monstre (pur ambiance) sur le canal de groupe — joué
     * par l'écran de table. Best-effort : ni le combat ni l'API ne dépendent de
     * l'audio (pas de bark configuré → simplement rien).
     */
    private function diffuserBark(Groupe $groupe, InstanceMonstre $instance, string $evenement): void
    {
        $bark = $this->barks->pourInstance($instance, $evenement);

        if ($bark === null) {
            return;
        }

        broadcast(new BarkDiffuse(
            $groupe, $bark['profil'], $bark['evenement'], $bark['nom'], $bark['texte'], $bark['url'],
        ));
    }

    /**
     * Victoire : quête terminée, or du butin du gabarit au pot commun,
     * retour au hub.
     *
     * @return array<string, mixed>
     */
    public function terminerQuete(Groupe $groupe, Quete $quete): array
    {
        $orButin = (int) data_get($quete->gabarit?->structure, 'butin.or_base', 0);

        $quete->update(['etat' => 'terminee']);

        Journal::ajouter($groupe, 'systeme', [
            'action' => 'quete_terminee',
            'quete_id' => $quete->id,
            'or_butin' => $orButin,
        ]);

        // ⚠ NARRER AVANT de basculer au hub. `diffuserRecit()` journalise, et
        // `Evenement.quete_id` se résout depuis la quête COURANTE du groupe :
        // après le `quete_courante_id => null` ci-dessous, la victoire serait
        // rattachée à aucune quête.
        //
        // C'est ici, et nulle part ailleurs, parce que `terminerQuete()` est le
        // point de passage UNIQUE des deux chemins de fin — vote de sortie et
        // objectif accompli. La table de correspondance de `ChoixController`
        // prévoyait bien un `victoire_quete`, mais aucune fin de quête ne
        // traverse ce contrôleur : la clé n'a jamais été atteinte. Constaté en
        // campagne réelle le 2026-08-20, sur QUATRE fins consécutives — le boss
        // final tombait et le journal enchaînait sur le vote de sortie sans un
        // mot, alors que le pack de la quête portait un texte de victoire écrit
        // par l'IA et payé.
        $this->diffuserRecit($groupe, $this->narration->pourQuete($quete, 'victoire_quete'));

        // Le butin du GABARIT : une quête construite (classique) n'a pas de gabarit, sa récompense est celle de
        // l'auteur (`FinDeQueteConstruite`). Versé par `Bourses` comme tout l'or du jeu.
        app(Bourses::class)->verser($groupe, $orButin);

        $groupe->update([
            'phase' => 'hub',
            'quete_courante_id' => null,
        ]);

        // ⚠ Les mercenaires RECRUTÉS (non captifs) PERSISTENT désormais
        // d'une quête à l'autre (chantier 1c, Wizards of Morcar, René
        // 2026-10-06) — seuls les CAPTIFS scénarisés de CETTE quête
        // (`mercenaire.captif`, jamais recrutés) et les morts (`etat !=
        // 'actif'`) sont purgés ici ; les survivants restent `actif` pour
        // être replacés au prochain `DemarreurQuete::demarrer()`.
        GroupeMercenaire::where('groupe_id', $groupe->id)
            ->where(function ($q) {
                $q->where('etat', '!=', 'actif')
                    ->orWhereHas('mercenaire', fn ($q2) => $q2->where('captif', true));
            })
            ->delete();

        // ALLIÉS APPELÉS (Fangwarden Armlet, Jungles of Delthrak) : le Raptor
        // survivant quitte le jeu avec la quête — AVANT l'entretien, qui ne
        // doit jamais payer une figure que personne n'a recrutée — et chaque
        // héros qui la termine rapproche d'un cran le réveil de ses brassards
        // dormants (« completes two quests without its assistance »).
        app(AlliesInvoques::class)->purger($groupe);
        $objetsReveilles = app(AlliesInvoques::class)->terminerQuete($groupe, $quete);

        // OBJETS DE QUÊTE (F2 du plan restes, 2026-10-29) : la clé de laiton ne sert qu'à la grille de cette carte, elle quitte le
        // sac à la fin de la quête, victoire ou retrait (`MotsClesEquipement::OBJET_DE_QUETE`, un seul lecteur : Equipement).
        $this->equipement->purgerObjetsDeQuete($groupe);

        // ENTRETIEN des mercenaires survivants (même chantier, décision de
        // René : « 10 po par mercenaire et par quête, pour TOUS les groupes »)
        // — réglé ICI, jamais sur un échec ({@see self::echouerQuete()}),
        // puisque c'est le seul des deux dénouements qu'une reprise ne peut
        // plus défaire.
        // PEACEKEEPER (Hopekins Rest, Wizards of Morcar) : 25 po par monstre que
        // chaque héros a réduit à 0 PV pendant CETTE quête — « at the end of that
        // quest ». Versé ICI, à la victoire seulement (jamais sur `echouerQuete()`),
        // et AVANT l'entretien : la prime de la quête sert à payer les mercenaires
        // qu'elle a menés, au même point du dénouement.
        $peacekeeper = $this->faveurs->reglerPeacekeeper($groupe, $quete);

        $entretien = $this->faveurs->reglerEntretien($groupe, (int) $quete->id);

        // Fin de quête : les snapshots de la quête sont purgés (rétention
        // du contrat « Snapshots & reprise » — on ne recharge pas une
        // quête gagnée).
        $this->sauvegarde->purgerQuete($groupe, $quete);

        // Montée de niveau par jalon (doc 01 §5) : quête sous_boss/boss_final
        // gagnée → +1 niveau par héros actif, broadcast `.niveau.monte` émis
        // AVANT le `.groupe.etat` final (null pour une quête normale).
        // MODE CLASSIQUE (2026-11-14) : pas de niveaux — l'étape est FERMÉE au registre (`EtapesCampagne::CLASSIQUE`), et
        // c'est ici, à son seul appelant en fin de quête, qu'on ne l'appelle pas : la garde lèverait son erreur nommée au
        // milieu d'une quête déjà marquée terminée. À la place, la campagne construite avance et la récompense de
        // l'auteur est versée aux bourses (`FinDeQueteConstruite`).
        $classique = $groupe->estClassique()
            ? app(\App\Partie\Classique\FinDeQueteConstruite::class)->regler($groupe, $quete)
            : null;
        $niveaux = $classique === null ? $this->monteeNiveau->appliquer($groupe, $quete) : null;

        // MODE HEROIC (lot H1) : les morts de la quête quittent le groupe — APRÈS la récompense, qu'ils ne reçoivent pas
        // (`Bourses::partager()` les écarte).
        if ($groupe->estClassique()) {
            app(\App\Partie\Classique\MortHeroic::class)->retirerLesMorts($groupe);
        }

        // FAVEUR DE HOPEKINS REST : AUCUN tirage ici (René, 2026-10-16). Le lieu se choisit AU HUB
        // qui suit cette victoire, par chaque héros (`FaveursHopekins::choisirLieu()`), dans une
        // campagne Wizards of Morcar — voir le docblock de `FaveursHopekins` (« RÈGLE DE CHOIX »).

        // Clôture de campagne (doc 05 §6) : la victoire du BOSS FINAL ouvre
        // automatiquement la fenêtre de clôture (broadcast `.cloture.ouverte`,
        // butin déjà versé au pot — l'or à partager l'inclut).
        if ($quete->type_jalon === 'boss_final') {
            $this->cloture->ouvrirVictoire($groupe);
        }

        return [
            'etat' => 'terminee', 'or_butin' => $orButin, 'niveaux' => $niveaux,
            // MODE CLASSIQUE : `{rang_suivant, recompense: [{personnage_id, nom, or}]}`, `null` pour tout autre groupe.
            'classique' => $classique,
            'mercenaires_entretien' => $entretien,
            'peacekeeper' => $peacekeeper,
            // Brassards réveillés par cette victoire (Fangwarden Armlet) :
            // `[{objet, personnage}]`, vide le plus souvent.
            'objets_reveilles' => $objetsReveilles,
        ];
    }

    /**
     * Grille tactique de la quête, cases occupées marquées (héros — même
     * tombés, C4 — et monstres actifs), avec une figurine exclue (celle qui
     * se déplace).
     */
    /**
     * Un AUTRE héros est-il au contact de ce monstre ?
     *
     * Frappe opportuniste du Rogue — « attacking a monster next to another
     * hero ». ⚠ « another » : l'attaquant ne se flanque pas lui-même, sans quoi
     * tout corps-à-corps donnerait le dé. Un héros tombé ne flanque pas non
     * plus : il est à terre, il ne menace personne.
     */
    /**
     * Somme d'une mécanique chez les héros DEBOUT au contact de `$cible`, le
     * défenseur exclu — les talents qui rayonnent sur les voisins (Bannière du
     * chevalier, Regard qui glace du barbare).
     *
     * ⚠ Le défenseur est exclu volontairement : un talent « aux héros à ton
     * contact » qui se compterait lui-même serait un bonus de défense
     * ordinaire, et le joueur ne verrait jamais la différence entre les deux.
     */
    private function sommeChezLesVoisins(Quete $quete, EtatPersonnageQuete $cible, string $mecanique): int
    {
        return (int) collect($this->detailChezLesVoisins($quete, $cible, $mecanique))->sum('valeur');
    }

    /**
     * `rarete_butin_amelioree` (Œil du prix, explorateur) : un talent qui
     * s'active tout seul se VOIT (2026-09-25). La mécanique décale TOUJOURS la
     * table de butin d'un cran quand le fouilleur la porte — il n'y a pas de
     * condition à vérifier, donc pas d'issue « n'a rien fait » à distinguer :
     * elle joue à chaque fouille de ce héros. Trois sites de tirage appellent
     * ce même point plutôt que de reformater l'annonce chacun à sa façon.
     */
    private function annoncerOeilDuPrix(Personnage $personnage): void
    {
        $noeud = $this->talents->noeud($personnage, 'rarete_butin_amelioree');

        if ($noeud !== null) {
            $this->annonces->annoncer($personnage, $noeud, 'tire un butin d\'une rareté supérieure');
        }
    }

    /**
     * Le MÊME calcul que {@see self::sommeChezLesVoisins()}, mais NOMMÉ —
     * un talent porté par un VOISIN (Bannière, Regard qui glace…) doit pouvoir
     * figurer dans `des.modificateurs` avec le nom de son porteur, pas
     * seulement sa somme.
     *
     * Voisin = AU CONTACT ORTHOGONAL (devant, derrière, à côté), pas en
     * diagonale : `Grille::sontAdjacentes()`, le point de passage unique du
     * contact (livret 2021, p. 10). Un allié en diagonale ne porte donc plus
     * sa Bannière ni son Cri — le détail est dans docs/regles/combat-et-tour.md.
     *
     * @return list<array{nom: string, valeur: int}>
     */
    private function detailChezLesVoisins(Quete $quete, EtatPersonnageQuete $cible, string $mecanique): array
    {
        $detail = [];

        foreach ($quete->etatsPersonnages()
            ->where('personnage_id', '!=', $cible->personnage_id)
            ->where('tombe', false)
            ->whereNotNull('position_x')
            ->with('personnage')
            ->get()
            ->filter(fn (EtatPersonnageQuete $voisin) => Grille::sontAdjacentes(
                (int) $voisin->position_x, (int) $voisin->position_y,
                (int) $cible->position_x, (int) $cible->position_y,
            carte: $quete->carte,
        )) as $voisin) {
            if ($voisin->personnage === null) {
                continue;
            }

            foreach ($this->talents->noeuds($voisin->personnage, $mecanique) as $noeud) {
                $valeur = (int) ($noeud->effet['valeur'] ?? 0);

                if ($valeur !== 0) {
                    $detail[] = ['nom' => $noeud->nom, 'valeur' => $valeur];
                }
            }
        }

        return $detail;
    }

    private function cibleFlanqueeParUnHeros(Quete $quete, InstanceMonstre $instance, Personnage $attaquant): bool
    {
        $emprise = $instance->monstre->emprise();
        $grille = $this->grille($quete);

        return $quete->etatsPersonnages()
            ->where('personnage_id', '!=', $attaquant->id)
            ->where('tombe', false)
            ->whereNotNull('position_x')
            ->get()
            ->contains(fn ($etat) => $grille->adjacenteAEmprise(
                (int) $instance->position_x, (int) $instance->position_y,
                $emprise['l'], $emprise['h'],
                (int) $etat->position_x, (int) $etat->position_y,
            ));
    }

    private function grille(
        Quete $quete,
        ?int $exceptPersonnageId = null,
        ?int $exceptInstanceId = null,
        ?int $exceptMercenaireId = null,
        bool $traverseRoche = false,
        bool $franchitAllies = false,
    ): Grille {
        return FabriqueGrille::pour(
            $quete, $exceptPersonnageId, $exceptInstanceId, $exceptMercenaireId, $traverseRoche, $franchitAllies,
        );
    }

    /**
     * Fin de round (tous les héros ont joué, ET tous les alliés qu'ils
     * contrôlent — chantier 3a) : la phase des monstres (s'il en reste).
     *
     * ⚠ Il n'y a PLUS de phase alliée dédiée ici depuis le 2026-10-04 : un
     * allié joue DANS le tour du héros qui le contrôle
     * ({@see OrdreDuTour::acteurActif()}, {@see self::resoudreTourAllie()}),
     * donc par construction, au moment où cette méthode est appelée (plus
     * aucun acteur en attente), tout allié éligible a déjà joué.
     *
     * @param  array<string, mixed>  $resultat
     * @return array<string, mixed>
     */
    private function jouerFinDeRound(array $resultat, Groupe $groupe, Quete $quete): array
    {
        // Plus aucun monstre : pas de phase de monstres à jouer — mais le tour
        // suivant doit quand même S'OUVRIR, sans quoi personne ne rejoue jamais
        // et le groupe reste enfermé dans un donjon vide (voir
        // `ouvrirNouveauTour()`).
        $sansMonstre = ! $quete->instancesMonstres()->where('etat', 'actif')->exists();

        // UN LOUP-GAROU joue son tour de Zargon même dans un donjon vidé (F7539 p. 10 : « Zargon controls them as a
        // monster for one turn »), et c'est la phase des monstres qui le ramène à sa forme humaine. Sans elle, le
        // héros resterait loup à jamais, inerte. Le donjon n'est donc clos qu'APRÈS son tour.
        // MODE CLASSIQUE (lot E2, 2026-11-27) : Zargon a encore à faire dans un donjon vidé quand une figure attend dans la
        // zone hors du plateau (G0052 q. 2 : « for the remainder of the quest, at the start of each of your turns ») ou
        // qu'une note attend son prochain tour : sa phase se joue, sans quoi la zone et la note se tairaient pour toujours.
        $zargonAJouer = $sansMonstre && $quete->estConstruite()
            && (\App\Partie\Classique\ReserveHorsPlateau::regle($quete) !== null
                || app(NotesDeQuete::class)->attend($quete, MotsClesQuete::TOUR_DU_MJ, ['tour' => (int) $quete->tours_mj + 1]));

        if ($sansMonstre && ! $zargonAJouer && ! app(MaledictionLoupGarou::class)->enFormeDans($quete)) {
            // DANGERS MOBILES AUTONOMES (2026-10-23) : Zargon joue son tour même dans un donjon NETTOYÉ — « donjon nettoyé »
            // ouvre la sortie, il ne ferme pas la quête. Sans cet appel, le rocher et la brume se figeraient au dernier monstre
            // tué. Appelé ICI seulement (la branche qui saute `phaseMonstres()`) : jamais deux fois dans un même round.
            $dangersDuTour = app(MoteurDanger::class)->avancer($groupe, $quete);

            if ($dangersDuTour !== []) {
                $resultat['tour_dangers'] = $dangersDuTour;
            }

            // ⚠ `$actions` capturé même SANS monstre : un héros peut tomber
            // sur SON PROPRE tour (piège, terrain, tir ami) et porter un
            // captif escorté — la reprise que `ouvrirNouveauTour()` déclenche
            // ne doit pas se perdre faute de `tour_monstres` pour la porter.
            $actions = [];
            $this->ouvrirNouveauTour($groupe, $quete, $actions);

            // Personne ne peut agir À L'OUVERTURE du round (gel, Étourdi, loup : tous les héros, ou leurs alliés) :
            // rien ne déclenche la phase suivante, et le groupe resterait figé. Zargon joue son tour tout de suite —
            // même garde que `phaseMonstres()`.
            if ($this->personneNePeutJouer($groupe, $quete)) {
                $actions = $this->rejouerPhaseMonstres($groupe, $quete, $actions, 0)['actions'];
            }

            // Toutes les annonces d'OUVERTURE du round (captif repris, rupture d'un sort, tour perdu, regain…) : `ouverture_de_tour` (ex-`captifs_repris`)
            // était un nom historique qui mentait sur le contenu (lot E4, remarque 5).
            if ($actions !== []) {
                $resultat['ouverture_de_tour'] = $actions;
            }

            return $this->donjonNettoye($resultat, $quete);
        }

        $resultat['tour_monstres'] = $this->phaseMonstres($groupe, $quete);

        // Relu APRÈS la phase : une note ou la zone hors du plateau ont pu poser des figures dans un donjon vidé.
        return ! $quete->instancesMonstres()->where('etat', 'actif')->exists() ? $this->donjonNettoye($resultat, $quete) : $resultat;
    }

    /**
     * Une attaque d'un allié contre un monstre (le défenseur est un monstre :
     * boucliers NOIRS, défense effective élite comprise). Met à jour les PV du
     * monstre, le réveille, journalise.
     *
     * ⚠ Avant le 2026-10-04 (chantier 3a), seule appelante : l'ancien pilotage
     * 100 % moteur de l'allié (choix automatique de la cible). Elle est
     * désormais appelée par {@see self::resoudreTourAllie()}, avec une cible
     * choisie par le JOUEUR plutôt que par le moteur — sa mécanique de combat
     * elle-même, inchangée.
     *
     * ⚠ **Limite nommée** : le second mouvement du Raptor (« move before and
     * after an attack », capacité `tacticien`) n'a plus de lecteur — le menu
     * d'un allié n'offre qu'UN déplacement et UNE attaque par tour, comme un
     * héros. À reconstruire si un Raptor rejoué le réclame.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreAttaqueAllie(Groupe $groupe, GroupeMercenaire $allie, InstanceMonstre $cible, int $desAttaque, string $portee, array $acteur, string $nom): array
    {
        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: max(0, $desAttaque),
            desDefense: $cible->defenseEffective(),
            typeDefenseur: TypeFigurine::Monstre,
            pvBodyDefenseur: (int) $cible->pv_body,
        );

        // UNIQUE point de passage de la mort d'un monstre — un monstre à
        // PHASES n'y meurt pas, il adopte la forme suivante. Même chemin
        // qu'un héros : un allié qui abat Gretzl la fait passer à sa forme
        // suivante exactement de la même façon.
        $resultatMort = $this->degats->infligerAMonstre(
            $cible, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_ALLIE, ['allie' => $nom],
        );

        // Être attaqué réveille un monstre endormi (cohérent avec les héros).
        $this->sorts->retirerConditionMonstre($cible, MoteurSorts::MONSTRE_ENDORMI);

        $payload = [
            'type' => 'attaque_allie',
            'allie' => $nom,
            // Qui frappe, en catalogue : c'est ce que la scène de table lit
            // pour l'ILLUSTRER (2026-10-01) — sans lui, elle prenait le
            // portrait du héros qui contrôle l'allié. `allie_id` lui donne SES
            // PV (la recrue, pas la fiche de catalogue).
            'mercenaire_id' => (int) $allie->mercenaire_id,
            'allie_id' => (int) $allie->id,
            'portee' => $portee,
            'cible' => [
                'instance_id' => $cible->id,
                'nom' => $cible->nomAffiche(),
            ],
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $resultat->degats,
            'pv_body_apres' => $resultatMort['pv_body'],
            'cible_vaincue' => $resultatMort['vaincu'],
            'changement_phase' => $resultatMort['changement_phase'],
            'reaction_monstre' => $resultatMort['reaction'],
            'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
            // Les faces réellement lancées (test en jeu, 2026-10-01) : la scène
            // d'un allié n'affichait AUCUN dé, quand le fil disait « 1 crâne ».
            // Même forme qu'une attaque de monstre (`MoteurDread`).
            ...$resultat->pourJournal(),
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * MISSION « SECOURIR » (chantier 3b, 2026-10-04, DEUX MODES depuis le
     * chantier « captifs-jetons » du 2026-10-05) — un héros au contact
     * libère le captif désigné par `parametres.allie_id`. Ce qu'il devient
     * dépend du PROFIL (`mercenaire.mode_captif`, vocabulaire fermé, lu ICI
     * et nulle part ailleurs — {@see \App\Models\Mercenaire}) :
     *  - **figurine** (Gothar) : `etat` passe à `'actif'`, allié ordinaire
     *    contrôlé par CE héros, pour le reste de la quête (chantier 3a — il
     *    jouera dans le tour de son libérateur).
     *  - **escorté** (le Prospecteur, la Princesse Millandriel) : `etat`
     *    passe à `'porte'` — PORTÉ par ce héros, jamais une figurine.
     *    `position_x`/`position_y` ne sont PLUS JAMAIS réécrits : ils
     *    restent la case d'origine, relue si le porteur tombe (voir
     *    {@see self::reprendreCaptifsPortes()}).
     *
     * `a_joue` est posé à `true` pour CE round dans les deux cas : il ne
     * joue pas le round même où il vient d'être libéré — pour le mode
     * figurine {@see ResolveurTour::ouvrirNouveauTour()} l'ouvre au round
     * suivant (comme le Squelette Hearthkin) ; le mode escorté, lui, n'a
     * simplement jamais de tour à ouvrir, ces colonnes restent inertes pour
     * lui.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreLibererCaptif(Groupe $groupe, Quete $quete, Personnage $personnage, array $option, array $parametres, array $acteur): array
    {
        $allieId = (int) ($option['parametres']['allie_id'] ?? $parametres['allie_id'] ?? 0);
        $captif = GroupeMercenaire::where('groupe_id', $groupe->id)
            ->where('id', $allieId)
            ->where('etat', 'captif')
            ->with('mercenaire')
            ->first();

        if ($captif === null || $captif->position_x === null) {
            throw ValidationException::withMessages(['option_id' => 'Ce captif n\'est plus là.']);
        }

        $this->verifierContactCaptif($quete, $personnage, $captif);

        $escorte = $captif->mercenaire?->estCaptifEscorte() ?? false;

        $captif->update([
            'etat' => $escorte ? 'porte' : 'actif',
            'recruteur_personnage_id' => $personnage->id,
            'a_deplace' => true, 'a_agi' => true, 'a_joue' => true,
        ]);

        $payload = [
            'type' => 'captif_libere',
            'personnage' => $personnage->nom,
            'allie' => $captif->mercenaire?->nom ?? 'Allié',
            'allie_id' => $captif->id,
            'mercenaire_id' => $captif->mercenaire_id,
            // MODE (chantier « captifs-jetons », 2026-10-05) : le client ne
            // doit pas deviner depuis `allie_id` ce que la libération vient
            // de produire — la DÉCISION est publiée ici, comme partout.
            'mode' => $escorte ? 'escorte' : 'figurine',
        ];

        // NOTE DE QUÊTE (lot E1) : « if Revelroot was freed » — le captif nommé par le slug de sa fiche.
        if ($quete->estConstruite() && $captif->mercenaire !== null) {
            app(NotesDeQuete::class)->signaler($quete, MotsClesQuete::CAPTIF_LIBERE,
                ['captif' => \App\Partie\Classique\CatalogueConstructeur::slug((string) $captif->mercenaire->nom)], $personnage);
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * MISSION « SECOURIR », mode ESCORTÉ (chantier « captifs-jetons »,
     * 2026-10-05) — un captif PORTÉ (`etat: 'porte'`) est REPRIS si le héros
     * qui le porte est tombé : « monsters take the prospector to room D »
     * (*The Mage of the Mirror* p. 23), généralisée à toute chute du
     * porteur, quelle qu'en soit la cause. Il redevient `'captif'` sur sa
     * case d'ORIGINE (jamais déplacée depuis sa pose — un porté ne bouge
     * jamais sur la grille) : à libérer de nouveau, jamais un échec de
     * quête, exactement la demande de René.
     *
     * Point de passage UNIQUE, appelé depuis `ouvrirNouveauTour()` — le
     * MÊME round-boundary que `verdictDeChute()` (TPK) juste au-dessus :
     * ni l'une ni l'autre de ces deux vérités ne se lit coup par coup, les
     * deux se referment quand le round se referme (voir le docblock
     * d'appel). ⚠ Effet automatique, donc ANNONCÉ — journal ET payload — à
     * l'instar de tout ce que cette méthode entoure dans `$actions`.
     *
     * @return list<array<string, mixed>>
     */
    private function reprendreCaptifsPortes(Groupe $groupe, Quete $quete): array
    {
        $payloads = [];

        $portes = GroupeMercenaire::where('groupe_id', $groupe->id)
            ->where('etat', 'porte')
            ->whereNotNull('recruteur_personnage_id')
            ->with('mercenaire', 'recruteur')
            ->get();

        foreach ($portes as $captif) {
            $porteur = $quete->etatsPersonnages()
                ->where('personnage_id', $captif->recruteur_personnage_id)
                ->first();

            if ($porteur === null || ! $porteur->tombe) {
                continue; // toujours porté, debout : rien à faire
            }

            $nomPorteur = $captif->recruteur?->nom ?? 'son porteur';

            // LOT E4 SUITE : un escorté SANS case de cette quête (il a suivi le groupe depuis une quête passée) n'a nulle part où
            // retourner : il est perdu pour la campagne, et le journal le dit. Écart nommé : la prison de la pièce D n'est pas là.
            if ($captif->position_x === null) {
                $captif->update(['etat' => 'vaincu', 'recruteur_personnage_id' => null]);

                $payload = [
                    'type' => 'captif_perdu',
                    'personnage' => $nomPorteur,
                    'allie' => $captif->mercenaire?->nom ?? 'Allié',
                    'allie_id' => $captif->id,
                    'mercenaire_id' => $captif->mercenaire_id,
                ];

                Journal::ajouter($groupe, 'action', $payload);
                $payloads[] = $payload;

                continue;
            }

            $captif->update(['etat' => 'captif', 'recruteur_personnage_id' => null]);

            $payload = [
                'type' => 'captif_repris',
                'personnage' => $nomPorteur,
                'allie' => $captif->mercenaire?->nom ?? 'Allié',
                'allie_id' => $captif->id,
                'mercenaire_id' => $captif->mercenaire_id,
            ];

            Journal::ajouter($groupe, 'action', $payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    /** Le captif est-il adjacent (orthogonal) au héros qui tente de le libérer ? */
    private function verifierContactCaptif(Quete $quete, Personnage $personnage, GroupeMercenaire $captif): void
    {
        $etat = $quete->etatsPersonnages()->where('personnage_id', $personnage->id)->first();

        if ($etat === null || $etat->position_x === null) {
            throw ValidationException::withMessages(['option_id' => 'Position inconnue.']);
        }

        $contact = Grille::sontAdjacentes(
            (int) $etat->position_x, (int) $etat->position_y,
            (int) $captif->position_x, (int) $captif->position_y,
        carte: $quete->carte,
    );

        if (! $contact) {
            throw ValidationException::withMessages(['option_id' => 'Ce captif n\'est pas à ton contact.']);
        }
    }

    /**
     * Tour d'un ALLIÉ JOUÉ PAR SON JOUEUR (chantier 3a, 2026-10-04) — reçu
     * depuis la manette du héros qui le contrôle (`ChoixController::choisir()`
     * route ici dès que le dernier menu du joueur porte un `allie_id`, à la
     * place du grand `match` de {@see self::resoudre()}). Revalide l'acteur
     * actif ({@see OrdreDuTour::acteurActif()}) : le résolveur reste seul juge
     * de ce qu'il accepte, le menu n'étant qu'une proposition.
     *
     * @param  array<string, mixed>  $option
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    public function resoudreTourAllie(Groupe $groupe, Quete $quete, GroupeMercenaire $allie, array $option, array $parametres): array
    {
        if (! app(OrdreDuTour::class)->estSonTourAllie($groupe, (int) $allie->id)) {
            throw ValidationException::withMessages(['option_id' => 'Ce n\'est pas le tour de cet allié.']);
        }

        // Fenêtre des annonces automatiques OUVERTE, comme pour un héros (`resoudre()`) : le trophée qu'un allié ramasse, et
        // la réponse du Defender qui suit, se rendent dans le RÉSULTAT — c'est lui que le fil en direct lit.
        app(TamponAnnonces::class)->ouvrir();

        try {
            $resultat = DB::transaction(function () use ($groupe, $quete, $allie, $option, $parametres) {
                $nom = $allie->mercenaire?->nom ?? 'Allié';
                $acteur = ['type' => 'allie', 'id' => $allie->id, 'nom' => $nom];

                $resultat = match ($option['type'] ?? null) {
                    'attaque' => $this->resoudreAttaqueDAllie($groupe, $quete, $allie, $parametres, $acteur, $nom),
                    'deplacement_allie' => $this->resoudreDeplacementDAllie($groupe, $quete, $allie, $parametres, $nom),
                    'deplacement_case_allie' => $this->resoudreDeplacementCaseAllie($groupe, $quete, $allie, $parametres, $nom),
                    default => $this->resoudreAttenteAllie($groupe, $allie, $nom),
                };

                $this->revelerDerriere($groupe, $quete, $this->portes->ouvrirParMonstresVaincus($groupe, $quete));
                $this->verifierFinDuCombat($quete);

                // ⚠ MÊME garde que `resoudre()`/`apresActionHeros()` : tant qu'un
                // acteur — héros OU un autre allié qu'il contrôle — attend encore,
                // la phase des monstres ne s'ouvre pas. Sans elle, le tour d'un
                // allié qui n'est pas le DERNIER acteur du round ouvrirait quand
                // même la phase des monstres — exactement l'inverse de « juste
                // après le héros qui le contrôle, avant le suivant ».
                $enAttente = app(OrdreDuTour::class)->acteurActif($groupe) !== null;

                if ($groupe->estEnTournoi()) {
                    // ARÈNE (lot A4) : l'allié est une figure du Challenger — son activation finie, le Defender répond.
                    if ((bool) $allie->fresh()?->a_joue) {
                        // TROPHÉE (décision de René, 2026-11-12) : un allié ramasse en FINISSANT son activation sur la case,
                        // comme un héros. L'annonce passe par le tampon générique, rendu dans le résultat ci-dessous.
                        app(\App\Partie\Arene\TropheesArene::class)->ramasserAllie($groupe, $quete, $allie->fresh(), $nom);
                        $resultat = $this->relaisArene($resultat, $groupe, $quete);
                    }
                } elseif (! $enAttente) {
                    $resultat = $this->jouerFinDeRound($resultat, $groupe, $quete);
                    $this->verifierFinDuCombat($quete);
                }

                if (! $quete->instancesMonstres()->where('etat', 'actif')->exists()) {
                    return $this->donjonNettoye($resultat, $quete);
                }

                return $resultat;
            });
        } catch (\Throwable $e) {
            app(TamponAnnonces::class)->vider();

            throw $e;
        }

        $annonces = app(TamponAnnonces::class)->vider();

        if ($annonces !== []) {
            $resultat['annonces_automatiques'] = $annonces;
        }

        return $resultat;
    }

    /**
     * @param  array<string, mixed>  $parametres
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function resoudreAttaqueDAllie(Groupe $groupe, Quete $quete, GroupeMercenaire $allie, array $parametres, array $acteur, string $nom): array
    {
        $merc = $allie->mercenaire;
        $cibleId = (int) ($parametres['cible_id'] ?? 0);
        $cible = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->whereNotNull('position_x')->with('monstre')->find($cibleId);

        if ($cible === null || $merc === null || $allie->position_x === null) {
            throw ValidationException::withMessages(['parametres.cible_id' => 'Cible illégale.']);
        }
        // Un allié sans dé d'attaque n'attaque pas (Sir Ragnar, livret de base q. 2 : « may not attack ») — le menu ne l'offre pas.
        if ((int) $merc->attaque < 1) {
            throw ValidationException::withMessages(['option_id' => "{$nom} ne peut pas attaquer."]);
        }

        $diagonales = in_array('attaque_diagonale', (array) ($merc->capacites ?? []), true);
        $grille = $this->grille($quete, exceptMercenaireId: $allie->id);
        $ax = (int) $allie->position_x;
        $ay = (int) $allie->position_y;
        $e = $cible->monstre->emprise();
        $adjacent = $grille->adjacenteAEmprise((int) $cible->position_x, (int) $cible->position_y, $e['l'], $e['h'], $ax, $ay, $diagonales);

        if (! $adjacent) {
            $visible = $merc->aDistance() && $grille->ligneDeVueEmprise(
                $ax, $ay, (int) $cible->position_x, (int) $cible->position_y, $e['l'], $e['h'], figuresBloquent: true,
            );

            if (! $visible) {
                throw ValidationException::withMessages(['parametres.cible_id' => 'Cette cible est hors de portée.']);
            }
        }

        $des = $adjacent ? (int) $merc->attaque : (int) ($merc->attaque_distance ?? $merc->attaque);
        // Mode classique (lot E2, *First Light* q. 9 C) : le Squelette du Cor dans la salle renforcée.
        $des += \App\Partie\Classique\CorRenforce::bonus($quete, $allie, 'attaque');
        $resultat = $this->resoudreAttaqueAllie($groupe, $allie, $cible, $des, $adjacent ? 'corps_a_corps' : 'distance', $acteur, $nom);

        $allie->update(['a_agi' => true]);

        return $resultat;
    }

    /**
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function resoudreDeplacementDAllie(Groupe $groupe, Quete $quete, GroupeMercenaire $allie, array $parametres, string $nom): array
    {
        $this->exigerAlliePasDejaBouge($allie);
        $cle = (string) ($parametres['cle'] ?? '');

        if (! str_starts_with($cle, 'vers:') || $allie->position_x === null) {
            throw ValidationException::withMessages(['parametres.cle' => 'Destination illégale.']);
        }

        $cibleId = (int) substr($cle, 5);
        $cible = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->whereNotNull('position_x')->with('monstre')->find($cibleId);

        if ($cible === null) {
            throw ValidationException::withMessages(['parametres.cle' => 'Destination illégale.']);
        }

        // ⚠ MÊME calcul que le menu (`MenuMoteur::genererMenuAllie()`) : une
        // destination qui n'aboutit pas est refusée ici aussi — le menu n'est
        // qu'une proposition, le résolveur reste seul juge (`ApprocheAllie`).
        $grille = $this->deplacement->grilleAllie($quete, $allie);
        $e = $cible->monstre->emprise();
        $trajet = app(ApprocheAllie::class)->trajet(
            $grille, (int) $allie->position_x, (int) $allie->position_y, $allie->vitesse(),
            (int) $cible->position_x, (int) $cible->position_y, $e['l'], $e['h'],
        );

        if ($trajet === null) {
            throw ValidationException::withMessages(['parametres.cle' => 'Destination illégale.']);
        }

        $arrivee = $trajet['arrivee'];

        $allie->update(['position_x' => $arrivee['x'], 'position_y' => $arrivee['y'], 'a_deplace' => true]);

        $payload = [
            'type' => 'deplacement_allie',
            'allie' => $nom,
            'allie_id' => (int) $allie->id,
            'vers' => $arrivee,
        ];

        Journal::ajouter($groupe, 'action', $payload, ['type' => 'allie', 'id' => $allie->id, 'nom' => $nom]);

        return $payload;
    }

    /**
     * Déplacement LIBRE d'un allié (2026-10-17) : `se_deplacer_case_allie`, `parametres:
     * {x, y}`. La case doit figurer dans `DeplacementHeros::destinationsAllie()`, recalculée
     * sur l'état présent : une case que le groupe ne voit pas (brouillard), occupée, ou hors
     * de la vitesse de l'allié est refusée (422), sans rien dépenser.
     *
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function resoudreDeplacementCaseAllie(Groupe $groupe, Quete $quete, GroupeMercenaire $allie, array $parametres, string $nom): array
    {
        $this->exigerAlliePasDejaBouge($allie);

        if (! is_numeric($parametres['x'] ?? null) || ! is_numeric($parametres['y'] ?? null) || $allie->position_x === null) {
            throw ValidationException::withMessages(['parametres' => 'Choisis d\'abord une case de destination.']);
        }

        $x = (int) $parametres['x'];
        $y = (int) $parametres['y'];

        // LA LISTE BLANCHE, relue : le menu n'est qu'une proposition, et le même calcul
        // que celui qui a publié les cases (`destinationsAllie()`) décide.
        if (! DeplacementHeros::figureParmi($this->deplacement->destinationsAllie($quete, $allie), $x, $y)) {
            throw ValidationException::withMessages([
                'parametres' => 'Destination illégale : cette case ne figure pas parmi les cases proposées.',
            ]);
        }

        $allie->update(['position_x' => $x, 'position_y' => $y, 'a_deplace' => true]);

        $payload = [
            'type' => 'deplacement_allie',
            'allie' => $nom,
            'allie_id' => (int) $allie->id,
            'vers' => ['x' => $x, 'y' => $y],
        ];

        Journal::ajouter($groupe, 'action', $payload, ['type' => 'allie', 'id' => $allie->id, 'nom' => $nom]);

        return $payload;
    }

    /** Un allié ne se déplace qu'une fois par tour : le créneau `a_deplace` le dit. */
    private function exigerAlliePasDejaBouge(GroupeMercenaire $allie): void
    {
        if ($allie->a_deplace) {
            throw ValidationException::withMessages(['option_id' => 'Cet allié a déjà bougé ce tour.']);
        }
    }

    /**
     * APERÇU du tour d'un ALLIÉ (2026-10-17) — `POST deplacement/apercu` quand le menu courant
     * porte `allie_id`. Le trajet de L'ALLIÉ, sur la même grille que son déplacement
     * (`DeplacementHeros::trajetAllie()`). Pas de `pieges` ni de `traverse_roche` : un allié ne
     * déclenche rien.
     *
     * @return array{atteignable: bool, raison: ?string, chemin: list<array{x: int, y: int}>, cout: int, restant: int, restant_apres: int, pieges: list<array<string, mixed>>, traverse_roche: bool}
     */
    public function apercuDeplacementAllie(Quete $quete, GroupeMercenaire $allie, int $x, int $y): array
    {
        $vitesse = $allie->vitesse();
        $trajet = $allie->a_deplace
            ? ['atteignable' => false, 'raison' => 'Cet allié a déjà bougé ce tour.', 'chemin' => [], 'cout' => 0]
            : $this->deplacement->trajetAllie($quete, $allie, $x, $y);

        return [
            ...$trajet,
            'restant' => $vitesse,
            'restant_apres' => $trajet['atteignable'] ? max(0, $vitesse - $trajet['cout']) : $vitesse,
            'pieges' => [],
            'traverse_roche' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function resoudreAttenteAllie(Groupe $groupe, GroupeMercenaire $allie, string $nom): array
    {
        $allie->update(['a_deplace' => true, 'a_agi' => true, 'a_joue' => true]);

        $payload = ['type' => 'attente_allie', 'allie' => $nom, 'allie_id' => (int) $allie->id];
        Journal::ajouter($groupe, 'action', $payload, ['type' => 'allie', 'id' => $allie->id, 'nom' => $nom]);

        return $payload;
    }

    /**
     * Le motif pour lequel ce COUP n'entame rien, ou `null` (`MotsClesAdversaires`). `invulnerable` : la
     * créature ne craint aucune arme (statues) ; `source` : l'arme employée n'est pas de celles qui la
     * blessent (Seigneur Sorcier), mains nues comprises. Lu aux deux chemins de frappe (ordinaire et flèche).
     */
    private function immuniteDuCoup(InstanceMonstre $instance, ?Objet $arme): ?string
    {
        if ($instance->casseArmeExemptees() !== null) {
            return self::SANS_EFFET_INVULNERABLE;
        }

        $sources = $instance->immunitesSorts()['sources'];

        return $sources !== null && ! in_array((string) $arme?->nom, $sources, true) ? self::SANS_EFFET_SOURCE : null;
    }

    /**
     * Brise l'arme qui vient de frapper une créature INVULNÉRABLE (`invulnerable_casse_arme`), sauf si elle
     * figure parmi les exemptées (Lame des Esprits : « does not break »). Elle quitte l'inventaire pour de bon,
     * comme la *Rouille* (`MoteurDread::sortDreadDestruction()`), et le combat du héros est recalculé. Retourne
     * le nom de l'arme brisée, ou `null`.
     */
    private function briserArmeFrappante(
        InstanceMonstre $instance,
        Personnage $personnage,
        ?Inventaire $ligne,
        ?Objet $arme,
    ): ?string {
        $exemptees = $instance->casseArmeExemptees() ?? [];

        if ($ligne === null || ! $ligne->exists || $arme === null || in_array((string) $arme->nom, $exemptees, true)) {
            return null;
        }

        $nom = (string) $arme->nom;
        $ligne->delete();
        $this->equipement->recalculerCombat($personnage->refresh());

        return $nom;
    }
}
