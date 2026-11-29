<?php

declare(strict_types=1);

namespace App\Partie;

use App\Engine\Des\DeRouge;
use App\Engine\Combat;
use App\Engine\Des\FaceDeCombat;
use App\Engine\Des\LanceurDes;
use App\Engine\MotsClesSort;
use App\Engine\MotsClesSortDread as Mot;
use App\Engine\OppositionMind;
use App\Engine\SortMental;
use App\Engine\TypeDegat;
use App\Engine\TypeFigurine;
use App\Models\Competence;
use App\Models\Condition;
use App\Models\EtatPersonnageQuete;
use App\Models\Groupe;
use App\Models\InstanceMonstre;
use App\Models\Inventaire;
use App\Models\Mobilier;
use App\Models\Monstre;
use App\Models\Personnage;
use App\Models\Quete;
use App\Models\SortDread;
use App\Support\Journal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Moteur de la magie du Chaos et des capacités de boss (doc 09 §4, contrat
 * « Sorts de Dread & capacités des boss »).
 *
 * USAGES : un lanceur (tier sous_boss ou boss) dispose d'un nombre limité
 * d'usages par rencontre — départ playtest :
 *   - sous_boss : USAGES_SOUS_BOSS = 2
 *   - boss      : USAGES_BOSS      = 3
 * Ils vivent en COLONNE (`instances_monstres.usages_dread`, et les deux
 * verrous `invocation_dread_utilisee`/`fuite_dread_utilisee`), réarmés à
 * chaque démarrage de quête par DemarreurQuete. ⚠ Ils tenaient auparavant en
 * cache (`Cache::forever`) : la règle consolidée du projet l'interdit, et le
 * symptôme aurait été indétectable — un compteur perdu retombe à 0, donc le
 * boss cesse silencieusement de lancer ses sorts pour le reste de la quête.
 * Étant en colonne, ils entrent AUSSI dans le snapshot : une reprise ne rend
 * plus au boss des sorts qu'il avait déjà dépensés.
 *
 * UNE FOIS PAR QUÊTE, POUR TOUTES LES FIGURES (règle générale, 2026-10-31) :
 * « Each monster may cast each spell they know once per quest, regardless of if
 * another monster has already cast that spell » (F9907 p. 4 ; F6646 p. 4 ; FL p. 6).
 * Une figure lance donc chacun de ses sorts au plus UNE fois par instance et par
 * quête. Le budget par palier reste le PLAFOND total : la règle retire des
 * répétitions, jamais un lancer. Ce qui peut se répéter est écrit par le texte, et
 * porté par sa propre forme : le « à volonté » (`sort_a_volonte`, qui ne consomme
 * rien et n'entre jamais au compteur), la réserve de cartes (`reserve_cartes`,
 * `CartesDread`), le compte nommé (`sorts_uniques` à compteur, Barak Tor). Un seul
 * compteur durable, `instances_monstres.sorts_dread_lances`, tenu par
 * `consommerUsage()` et lu par `sortsLancables()`.
 *
 * PALIER : `sorts_dread.palier` est un tier MINIMUM (doc 09 §4 — « les
 * sous-boss lancent déjà les sorts mineurs, le boss final ajoute les sorts
 * vilains »). Un sous-boss ne lance donc jamais Invocation, Commandement ni
 * Fuite, même si son répertoire les liste : c'est ce qui fait qu'un même
 * archétype nommé (config/archetypes_lanceurs.php) monte en puissance avec le
 * tier de la créature qui le porte, au lieu de donner tout, tout de suite.
 *
 * LIGNE DE VUE : un sort de Dread exige la vue sur sa cible, exactement comme
 * un sort de héros (« nécessaire pour lancer un sort ou observer une cible »,
 * LR p. 14). Le filtre est le MÊME des deux côtés — figures interposées
 * bloquantes —, sans quoi le MJ jouerait une autre règle que les joueurs : le
 * boss foudroyait un héros à l'autre bout du donjon, dans une salle jamais
 * ouverte, à travers les murs.
 *
 * SORTS DE DREAD — résolution identique aux sorts héros (doc 02 §5, S2) :
 *   - dégâts (Trait de Chaos, Tempête de feu) : Engine\Combat, défense
 *     applicable, type héros ;
 *   - contrôle (Frayeur, Sommeil, Commandement) : Engine\SortMental sur le
 *     Mind du héros (attribut_mind) — binaire, Mind 0 immunisé ;
 *   - invocation (Invocation de morts-vivants) : 2 Squelettes sur cases
 *     libres adjacentes, 1×/rencontre (usage séparé en cache) ;
 *   - fuite (Fuite) : téléportation sur la case libre la plus éloignée,
 *     1×/rencontre.
 *
 * CAPACITÉS (monstres.capacites JSON) :
 *   - invocation     : même mécanique que le sort, sbires de base — elle
 *     PARTAGE le verrou 1×/rencontre du sort, pour qu'un Seigneur qui porte
 *     les deux n'invoque pas deux fois ; elle ne coûte en revanche aucun
 *     usage de Dread, c'est une capacité, pas un sort ;
 *   - frappe_de_zone : attaque touche TOUS les héros adjacents (un jet/cible) ;
 *   - regeneration   : +1 PV Body au début de son tour (plafonné au max du catalogue) ;
 *   - resistance_magique : +2 dés de défense quand un héros lui lance un sort de
 *     dégâts — branchement dans MoteurSorts::bonusDefenseResistanceMagique() ;
 *   - charge         : si hors contact mais joignable ce tour : déplacement
 *     puis attaque à +1 dé ;
 *
 * CAPACITÉS DES EXTENSIONS (Jungles of Delthrak, livret p. 48-49 — règles
 * citées dans reference/18_extensions.md, portées le 2026-08-10) :
 *   - agile          : « ignore terrain gênant/mobilier/héros en se
 *     déplaçant » — les murs, eux, tiennent ;
 *   - tacticien      : « +1 dé d'attaque contre une cible flanquée par un
 *     autre monstre » (la seconde moitié de la carte, bouger AVANT et APRÈS
 *     son action, n'est pas portée : le tour de monstre ne fractionne pas) ;
 *   - venimeux       : « dégât = paralysie, jet de 1 dé rouge pour résister
 *     sur 5-6, sinon jeton venin jusqu'à la fin du tour suivant » ;
 *   - racines_entravantes : « un héros entrant dans une case adjacente au
 *     monstre voit son mouvement stoppé net » — appliqué côté héros, dans
 *     ResolveurTour, là où les pièges tronquent déjà le chemin.
 *
 * CAPACITÉS DE FIRST LIGHT (carte « Dragon », FL-Q p. 6-7 — doc 18 §6.1bis,
 * portées le 2026-09-30) :
 *   - vol_draconique : « Draconic Flight » — UN budget de déplacement coupé
 *     en DEUX jambes autour d'UNE action (`tourDraconique()`, 2026-10-16) :
 *     « partial movement, perform an action, and then finish its movement ».
 *     Le chemin traverse les FIGURES, jamais le mobilier ni les murs
 *     (`Grille::autoriserFranchissementFigures()`, le mode déjà écrit pour
 *     Patinage), et jamais ne s'arrête sur une case occupée
 *     (`Grille::empriseArretPossible()`). Sans bonus d'attaque : la carte
 *     n'en donne aucun. La règle de coupure est écrite sur `tourDraconique()` ;
 *   - sort_a_volonte : capacité PARAMÉTRÉE (`['sort' => 'Boule de
 *     Flammes']`) — le sort qu'elle nomme échappe au compteur `usages_dread`
 *     pour CETTE instance SEULE (`sortAVolonte()`), chaque lancer coûtant
 *     toujours l'action du tour. Trois porteurs, chacun cité par son texte :
 *     le Dragon (Boule de Flammes), le Bloomrot Scion et le Spectre (Canaliser
 *     l'Effroi — bridé à 1/rencontre jusqu'au 2026-11-05, divergence retirée
 *     par René).
 *
 * DÉCISION DE SORT (choisirSort) — priorités, premier match gagne, sur les
 * seuls héros EN VUE :
 *   1. Tempête de feu si ≥ 2 héros DANS SA ZONE (case du lanceur + 4
 *      orthogonales) — le compte se fait sur la zone réelle, pas sur le nombre
 *      de héros debout dans la quête : la priorité 1 était sinon accordée à un
 *      sort qui ne touchait personne, et l'usage était brûlé pour rien ;
 *   2. Trait de Chaos sur un héros en vue ;
 *   3. Tempête de feu même pour un seul héros dans la zone ;
 *   4. Sommeil / Frayeur / Commandement sur le héros au Mind le plus FAIBLE
 *      **que ce sort peut encore affecter** — la cible est choisie par
 *      `cibleControle()`, le MÊME point de passage que la résolution, sinon
 *      le moteur renonce au sort en regardant un héros et le lance sur un
 *      autre ;
 *   5. Invocation si ≤ 1 autre monstre actif (verrou 1×/rencontre) ;
 *   6. Fuite si pv_body < 25 % du max (verrou 1×/rencontre).
 *
 * ⚠ RÉSERVE DE CARTES (Against the Ogre Horde, 2026-10-16) : Nexrael, Xenloth et Festral lancent « a reserve of N cards »
 * PAR SORT — `CartesDread`, capacité `reserve_cartes` ; le budget est alors DÉRIVÉ des cartes en main
 * (`usagesRestants()`), une carte est défaussée (*Mind Burst*) ou prêtée (*Mind Lock*, *Dominate*) selon `effet.carte`. Trois
 * sorts neufs : *Mind Burst* (`sortDreadMindBurst()`, l'écart de crânes, le perdant paie), *Mind Lock* (`sortDreadControle()`
 * + `VerrouMental`) et *Dominate* (`sortDreadDomination()`, le MJ joue le héros par `HerosJoueParLeMj`). Un lanceur de tier
 * `base` lance désormais aussi (`aUnRepertoire()`, lu par `ResolveurTour::jouerMonstreEveille()`).
 *
 * ⚠ Trois familles de plus depuis le plan glace, phase 2 (2026-09-06) — Gel de
 * l'Esprit (`TYPE_MIND`), Mur de Glace (`TYPE_TERRAIN`), Patinage
 * (`TYPE_DEPLACEMENT`). La liste ci-dessus décrit la logique HISTORIQUE
 * d'avant le passage au score générique (`scoreSort()`) ; leur rang exact
 * (95 / 50 / 45) est documenté là où il est décidé, pas ici.
 */
final class MoteurDread
{
    /**
     * Usages de sorts de Dread par rencontre — valeurs playtest.
     *
     * ⚠ `USAGES_BASE` est né avec les cartes officielles (2026-09-04) : les
     * extensions donnent la magie à des créatures ORDINAIRES — le Dread
     * Cultist, le Specter et le Blightweaver sont de tier `base` et lancent
     * chacun leurs sorts « 1 fois par quête » (doc 18). Sans usage, leur
     * répertoire n'aurait jamais rien produit.
     *
     * Le Specter, dont la carte dit « à volonté », n'y est plus soumis pour ce
     * sort-là depuis le 2026-11-05 (`sort_a_volonte`, René).
     */
    public const USAGES_BASE = 1;

    public const USAGES_SOUS_BOSS = 2;

    public const USAGES_BOSS = 3;

    /** Bonus de dés de défense de la capacité Résistance magique. */
    public const BONUS_RESISTANCE_MAGIQUE = 2;

    /** Condition posée par une créature venimeuse (Jungles of Delthrak). */
    public const CONDITION_ENVENIME = 'Envenimé';

    /**
     * La `source` du pivot d'un venin. Les conditions de ce genre — posées par la phase des
     * monstres, comptées en TOURS DE LA VICTIME — se reconnaissent à elle : la pose
     * (`dureeAPoserSurHeros()`) et la fin (`expirerALaFinDuTourDeLaVictime()`)
     * la lisent toutes deux.
     */
    public const SOURCE_VENIN = 'venin';

    /** Condition posée par l'étreinte du Yéti (The Frozen Horror). */
    public const CONDITION_AGRIPPE = 'Agrippé';

    /** Nombre de sbires invoqués par sort/capacité d'invocation. */
    public const NB_SBIRES_INVOQUES = 2;

    /** Seuil de PV (fraction du max) déclenchant la Fuite. */
    public const SEUIL_FUITE = 0.25;

    /** Seule destination de Fuite que le moteur sache atteindre (voir `sortDreadFuite()`). */
    public const FUITE_CASE_ELOIGNEE = 'case_la_plus_eloignee';

    /**
     * Ordre des paliers de `sorts_dread.palier` : un palier est un tier
     * MINIMUM. Un palier inconnu vaut 0 — fail open, comme partout ailleurs
     * dans le moteur : une donnée de référence manquante ne doit jamais
     * durcir le jeu en silence.
     */
    private const RANG_PALIER = ['base' => 0, 'sous_boss' => 1, 'boss' => 2];

    public function __construct(
        private readonly LanceurDes $des,
        private readonly MoteurSorts $sorts,
        private readonly MoteurDegats $degats,
        private readonly Talents $talents,
        private readonly AnnoncesTalents $annonces,
    ) {}

    /**
     * Ids des monstres qui ont DÉJÀ joué dans la phase des monstres en cours.
     * Posé par `ResolveurTour::phaseMonstres()` avant chaque activation : le
     * seul moyen pour *Orc Berserker* de refuser « an Orc that has already
     * moved or attacked » sans que le moteur de sorts connaisse la boucle de
     * phase. Éphémère par nature (une phase = une requête), jamais durable.
     *
     * @var list<int>
     */
    private array $monstresDejaJoues = [];

    /** @param list<int> $ids */
    public function definirMonstresDejaJoues(array $ids): void
    {
        $this->monstresDejaJoues = array_values(array_map('intval', $ids));
    }

    // ------------------------------------------------------------------
    // Gestion des usages (DemarreurQuete + fin de rencontre)
    // ------------------------------------------------------------------

    /**
     * Réarme les usages de Dread de tous les lanceurs de la quête.
     * Appelé par DemarreurQuete au démarrage de chaque quête.
     */
    public function reinitialiserUsages(Quete $quete): void
    {
        foreach ($quete->instancesMonstres()->with('monstre')->get() as $instance) {
            $this->reinitialiserUsagesInstance($instance, $quete);
        }
    }

    /**
     * Réarme les usages d'une instance précise (utile à l'invocation de sbires,
     * qui sont créés en cours de quête — les sbires de base n'ont pas de sorts).
     */
    public function reinitialiserUsagesInstance(InstanceMonstre $instance, Quete $quete): void
    {
        // Le budget se lit sur la fiche de RÉFÉRENCE : une forme de pioche garde le budget de Qwindrak (boss).
        $tier = $instance->ligneDeReference()->tier ?? 'base';

        // SORCIERS DE MORCAR (`sorts_uniques`) : « At the beginning of a new
        // quest, each Sorcerer in that quest starts with a full set of six
        // spells » — le budget est le RÉPERTOIRE ENTIER (un usage par sort,
        // chaque sort une seule fois ; `budgetSortsUniques()` compte le nombre
        // écrit pour un sort nommé, Barak Tor « can cast fear twice »), et la
        // liste des sorts déjà lancés repart à vide. Le budget est le répertoire,
        // et la règle « chaque sort une seule fois » vaut pour toutes les figures
        // (`sortsLancables()`) : ce qui est propre au sorcier nommé, c'est le
        // palier levé et le compte écrit.
        // PROFIL D'AUTEUR (lot E1) : un usage par sort écrit, chaque sort une fois (`sortsLancables()`).
        $deLAuteur = self::sortsDeLAuteur($instance);
        if ($deLAuteur !== null) {
            $instance->update([
                'usages_dread' => count($deLAuteur),
                'sorts_dread_lances' => [],
                'invocation_dread_utilisee' => false,
                'fuite_dread_utilisee' => false,
                'capacites_reactives_utilisees' => [],
            ]);

            return;
        }

        if ($this->aCapacite($instance, 'sorts_uniques')) {
            $instance->update([
                'usages_dread' => $this->budgetSortsUniques($instance),
                'sorts_dread_lances' => [],
                'invocation_dread_utilisee' => false,
                'fuite_dread_utilisee' => false,
                'capacites_reactives_utilisees' => [],
            ]);

            return;
        }

        // SORCIERS DU DREAD D'AGAINST THE OGRE HORDE (`reserve_cartes`) : « uses a reserve of 4 cards »,
        // « 3 cards for each spell », « 5 cards for each spell » (F9528 p. 31, 35, 37). Le budget est une
        // RÉSERVE DE CARTES PAR SORT, pleine à chaque placement (`CartesDread`) — ni le budget par palier,
        // ni « chaque sort une fois ». `usages_dread` n'est pas écrit : le nombre de lancers possibles est
        // DÉRIVÉ des cartes en main (`usagesRestants()`), jamais une seconde copie qui dériverait.
        if (CartesDread::aUneReserve($instance)) {
            CartesDread::armer($instance);
            $instance->update([
                'invocation_dread_utilisee' => false,
                'fuite_dread_utilisee' => false,
                'capacites_reactives_utilisees' => [],
            ]);

            return;
        }

        // ⚠ Un monstre de tier `base` reçoit un usage S'IL A UN RÉPERTOIRE, et
        // seulement dans ce cas : c'est la condition qui garde la porte fermée
        // pour les 25 créatures ordinaires qui ne lancent rien, tout en
        // l'ouvrant au Cultiste du Dread, au Spectre et au Tisseur putride, à
        // qui la doc 18 donne expressément des sorts. Tester le tier seul,
        // comme avant, les rendait muets ; ne tester que le répertoire aurait
        // donné trois usages à un gobelin que l'IA aurait décoré d'un sort.
        $usages = match ($tier) {
            'boss' => self::USAGES_BOSS,
            'sous_boss' => self::USAGES_SOUS_BOSS,
            default => $this->repertoireDe($instance) === [] ? 0 : self::USAGES_BASE,
        };

        // Capacités réactives à usage unique du monstre à phases
        // (increvable_une_fois, reactions_defense) : réarmées à CHAQUE
        // placement — une nouvelle rencontre, jamais un changement de phase
        // (voir la migration qui ajoute la colonne) — qu'il ait ou non un
        // répertoire de sorts. Hors du `if ($usages === 0) return` qui suit :
        // sans lui, un monstre de tier `base` qui porterait un jour l'une de
        // ces capacités resterait muet, sa réinitialisation jamais atteinte.
        $instance->update(['capacites_reactives_utilisees' => []]);

        if ($usages === 0) {
            return;
        }

        // Une nouvelle rencontre repart sans aucun sort lancé : `sortsLancables()` lit cette liste.
        $instance->update([
            'usages_dread' => $usages,
            'sorts_dread_lances' => [],
            'invocation_dread_utilisee' => false,
            'fuite_dread_utilisee' => false,
        ]);
    }

    /** Usages restants pour cette instance (0 si jamais réarmée). */
    public function usagesRestants(InstanceMonstre $instance, Quete $quete): int
    {
        // Un Sorcier à RÉSERVE DE CARTES : il lui reste autant de lancers que de cartes en main.
        if (CartesDread::aUneReserve($instance)) {
            return CartesDread::total($instance);
        }

        return (int) $instance->usages_dread;
    }

    /** Consomme un usage (ne descend pas en dessous de 0). */
    private function consommerUsage(InstanceMonstre $instance, Quete $quete, ?SortDread $sort = null): void
    {
        // Un Sorcier à RÉSERVE DE CARTES (`CartesDread`) : le sort DÉFAUSSE une carte (*Mind Burst* :
        // « each time they cast Mind Burst, they discard one of their spell cards ») ou la PRÊTE (*Mind
        // Lock*, *Dominate*) — et une carte prêtée ne quitte la main qu'au moment où le sort PREND
        // (`VerrouMental::enregistrer()`) : « if no skulls are scored against the defender, the spell has no
        // effect », donc aucune carte n'est donnée à un héros qui n'est pas gelé.
        if (CartesDread::aUneReserve($instance)) {
            if ($sort !== null && data_get($sort->effet, 'carte') === Mot::CARTE_DEFAUSSEE) {
                CartesDread::depenser($instance, $sort->nom);
            }

            return;
        }

        $maj = ['usages_dread' => max(0, (int) $instance->usages_dread - 1)];

        // « Each monster may cast each spell they know once per quest » (règle générale, 2026-10-31) : on
        // retient QUEL sort est parti, pour TOUTE figure. UN NOM PAR LANCER, sans dédoublonner : un sort qu'un
        // livret donne deux fois (`['Frayeur' => 2]`) doit se voir deux fois (`sortsLancables()` compte). Le sort
        // « à volonté » n'arrive pas ici : ses appelants ne dépensent rien pour lui.
        if ($sort !== null) {
            $maj['sorts_dread_lances'] = [
                ...(array) ($instance->sorts_dread_lances ?? []),
                $sort->nom,
            ];
        }

        $instance->update($maj);
    }

    /**
     * Combien de fois CE sort peut partir pour cette figure : UNE fois (la règle générale), ou le nombre que
     * le livret écrit pour lui (`['Frayeur' => 2]`, Seigneur Sorcier de Barak Tor). Ne lit que la forme paramétrée :
     * la forme nue, « chacun une fois », est une liste et ne porte aucun nombre.
     */
    private function lancersPermis(InstanceMonstre $instance, string $sort): int
    {
        $parametre = $instance->capaciteParametree('sorts_uniques');

        return is_array($parametre) ? max(1, (int) ($parametre[$sort] ?? 1)) : 1;
    }

    /** Le budget d'un sorcier `sorts_uniques` : la somme de ce que chacun de ses sorts peut lancer. */
    private function budgetSortsUniques(InstanceMonstre $instance): int
    {
        return array_sum(array_map(
            fn (string $sort) => $this->lancersPermis($instance, $sort),
            $this->repertoireDe($instance),
        ));
    }

    // ------------------------------------------------------------------
    // Point d'entrée : tour scripté d'un boss/sous-boss (appelé par ResolveurTour)
    // ------------------------------------------------------------------

    /**
     * Joue le tour Dread d'un boss/sous-boss : régénération d'abord, puis
     * sort de Dread si usages restants, sinon Charge si applicable, sinon
     * le comportement de base est laissé à ResolveurTour::jouerMonstre.
     *
     * Retourne null si aucune action Dread n'a été jouée (résolveur de base
     * prend le relais), ou le payload de l'action jouée.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles  héros debout non cachés
     * @return array<string, mixed>|null
     */
    /**
     * Correspondance des conditions de HÉROS que posent les sorts de contrôle
     * de Dread vers les conditions de MONSTRE, pour le *Bâton Ancien*.
     *
     * ⚠ `Commandé` n'y figure pas, et pas par oubli : aucune condition de
     * monstre ne dit « attaque les tiens », et en inventer une aurait produit
     * la clé décorative que le projet traque. Le reflet du Commandement est donc
     * JOUÉ sur-le-champ par `ResolveurTour::subirRefletDeSort()`.
     *
     * @var array<string, string>
     */
    public const REFLET_CONDITIONS = [
        'Apeuré' => MoteurSorts::MONSTRE_TERRIFIE,
        'Endormi' => MoteurSorts::MONSTRE_ENDORMI,
    ];

    /**
     * SHIFT REALITY (Magrian, Rise of the Dread Moon p. 33) : « Use at the start of Zargon's turn. Magrian casts one
     * Dread spell it knows. » Une fois par rencontre (capacité `realite_decalee`, `reactions_defense`), jouée au début du
     * tour du MJ par `ResolveurTour::phaseMonstres()`, avant les créatures. Le sort passe par le chemin ordinaire des
     * sorts de Dread (`choisirSort()` puis `lancerSortDread()`) et paie son budget comme tout lancer, sauf s'il est
     * « à volonté ». Aucun sort utilisable ce tour-ci : la capacité n'est pas dépensée et ne fait rien.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return list<array<string, mixed>>
     */
    public function realiteDecalee(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles): array
    {
        if (! $instance->reactionDisponible(\App\Engine\MotsClesReactionMj::REALITE_DECALEE)
            || $instance->controle_par !== null
            || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_ENDORMI)
            || $this->sorts->monstreA($instance, MoteurSorts::MONSTRE_PARALYSE)) {
            return [];
        }

        $enVue = $this->ciblesEnVue($quete, $instance, $cibles);
        $sort = $this->choisirSort($groupe, $quete, $instance, $cibles, $enVue);

        if ($sort === null) {
            return [];
        }

        $instance->consommerReaction(\App\Engine\MotsClesReactionMj::REALITE_DECALEE);

        if ($sort->nom !== $this->sortAVolonte($instance)) {
            $this->consommerUsage($instance, $quete, $sort);
        }

        $acteur = ['type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche()];
        $annonce = [
            'type' => 'reaction_monstre',
            'instance_id' => (int) $instance->id,
            'nom' => $instance->nomAffiche(),
            'mecanique' => \App\Engine\MotsClesReactionMj::REALITE_DECALEE,
            'sort' => $sort->nom,
        ];

        Journal::ajouter($groupe, 'combat', $annonce);

        return [$annonce, $this->lancerSortDread($groupe, $quete, $instance, $sort, $cibles, $enVue, $acteur)];
    }

    public function jouerTourDread(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
    ): ?array {
        $action = $this->jouerTourDreadBrut($groupe, $quete, $instance, $cibles);

        return $action === null ? null : $this->signerLanceur($action, $instance);
    }

    /** Les types d'action d'un SORT DE DREAD LANCÉ (un sort « sans effet » reste un sort lancé). */
    public const TYPES_SORT_LANCE = ['sort_dread', 'sort_dread_annule'];

    /**
     * Le tour joué contient-il un sort de Dread LANCÉ, seul ou après la régénération ? Lu par le pas que le
     * Sorcier peut faire après son sort (`ResolveurTour::avancerApresSortDread()`).
     *
     * @param  array<string, mixed>  $action
     */
    public static function contientUnSortLance(array $action): bool
    {
        if (($action['type'] ?? null) === 'actions_composites') {
            return array_filter((array) ($action['actions'] ?? []), fn ($a) => is_array($a) && self::contientUnSortLance($a)) !== [];
        }

        return in_array($action['type'] ?? null, self::TYPES_SORT_LANCE, true);
    }

    /**
     * Pose le LANCEUR sur chaque sort de Dread que ce tour a rendu.
     *
     * ⚠ Point de passage UNIQUE de l'en-tête (2026-10-09) : les dix-neuf payloads
     * `sort_dread` ne portaient pas le nom du sorcier, et le fil de combat y
     * suppléait par le nom de l'ACTEUR — le héros qui venait de jouer en direct,
     * le sorcier à la reconnexion. D'où « Maître des orages — » devant
     * Foudroiement mais pas devant Tremblement de terre, et « Aldric — Foudroiement »
     * en direct. Le serveur publie la décision : `lanceur`, une fois, ici.
     *
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function signerLanceur(array $action, InstanceMonstre $instance): array
    {
        if (($action['type'] ?? null) === 'actions_composites') {
            $action['actions'] = array_map(
                fn ($a) => is_array($a) ? $this->signerLanceur($a, $instance) : $a,
                (array) ($action['actions'] ?? []),
            );

            return $action;
        }

        if (in_array($action['type'] ?? null, self::TYPES_SORT_LANCE, true) && ! isset($action['lanceur'])) {
            $action['lanceur'] = ['instance_id' => (int) $instance->id, 'nom' => $instance->nomAffiche()];
        }

        return $action;
    }

    /**
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return array<string, mixed>|null
     */
    private function jouerTourDreadBrut(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
    ): ?array {
        $nomMonstre = $instance->nomAffiche();
        $acteur = ['type' => 'monstre', 'id' => $instance->id, 'nom' => $nomMonstre];

        // PREMIER TOUR DE DREAD (`double_sort` { premier_tour }, Kavra : « On her first turn only, she may cast
        // both spells simultaneously », G0053 p. 11). Lu AVANT d'être compté, puis compté : la colonne est durable
        // (snapshot compris), jamais un cache. Un tour sauté par paralysie ou sommeil n'entre pas ici, donc ne
        // compte pas : c'est le premier tour où le sorcier AGIT.
        $premierTour = (int) $instance->tours_dread_joues === 0;
        $instance->update(['tours_dread_joues' => (int) $instance->tours_dread_joues + 1]);

        // Collecte les actions Dread jouées ce tour (régénération + action principale).
        $actions = [];

        // « Until the start of the spellcaster's next turn » (*Shield of
        // Protection*) : le bouclier tombe ICI, au début du tour de SON lanceur —
        // le seul « début de tour » qu'un moteur par round possède.
        $expiration = $this->expirerBuffsAuTourDuLanceur($groupe, $quete, $instance, $acteur);

        if ($expiration !== null) {
            $actions[] = $expiration;
        }

        // 0. Entretien du Mur de Glace : « chaque case dure tant que le
        //    lanceur la voit ». Rejoué au DÉBUT de CHAQUE tour de CE monstre
        //    — qu'il recaste ou non ce tour-ci — exactement comme le style du
        //    Moine se recharge en tête de tour : c'est le seul « début de
        //    tour » qu'un moteur par round possède. Sans effet et sans coût
        //    pour les 99 % de monstres qui n'ont jamais posé la moindre case
        //    (`entretienMurDeGlace()` sort tôt s'il n'y a rien à sa charge).
        $entretien = $this->entretienMurDeGlace($groupe, $quete, $instance, $acteur);

        if ($entretien !== null) {
            $actions[] = $entretien;
        }

        // 1. Régénération : +1 PV Body au DÉBUT du tour (avant toute action).
        //    Une créature BRÛLÉE ne régénère plus : « damage done by fire is
        //    permanent and cannot be regenerated » (carte du troll). Le feu est
        //    la réponse au troll, et il faut que ça se voie en jeu.
        if ($this->aCapacite($instance, 'regeneration') && ! $instance->brule) {
            $regenPayload = $this->appliquerRegeneration($groupe, $instance, $acteur);

            if ($regenPayload !== null) {
                $actions[] = $regenPayload;
            }
        }

        // 1 bis. Draconic Flight (First Light) : le tour FRACTIONNÉ remplace à la fois le sort seul
        //    (étape 2 ci-dessous) et le vol d'un bloc (ancienne étape 5). Il choisit lui-même le sort
        //    de chaque case candidate (`sortALaCase()`), donc il ne peut pas être refait par l'étape 2.
        //    Sans trajet ni action, il rend `null` et le tour retombe sur le comportement de base.
        if ($this->aCapacite($instance, 'vol_draconique') && $cibles->isNotEmpty()) {
            $tour = $this->tourDraconique($groupe, $quete, $instance, $cibles, $acteur) ?? [];

            if ($actions === [] && $tour === []) {
                return null;
            }

            return $this->fusionnerActions([...$actions, ...$tour]);
        }

        // 2. Sort de Dread si usages restants et répertoire non vide (archétype
        //    nommé inclus — 3.8 : le répertoire peut venir de l'archétype même si
        //    le champ brut sorts_dread est vide).
        //
        //    ⚠ LES CIBLES DE SORT SONT CELLES QU'IL VOIT, pas tous les héros
        //    debout de la quête. `$cibles` reste la liste complète : elle sert
        //    encore à la Fuite (on ne se sauve pas d'un ennemi au prétexte
        //    qu'un mur le masque) et à la Charge (qui a besoin d'un chemin, pas
        //    d'une ligne de vue).
        //
        //    ⚠ « À VOLONTÉ » (First Light, carte Dragon) — `sortAVolonte()`
        //    nomme le SEUL sort de CETTE instance qui échappe au compteur. La
        //    porte s'ouvre donc aussi à 0 usage restant, mais seulement si le
        //    sort choisi EST celui-là : sans ce second verrou, un lanceur qui
        //    aurait à la fois un sort à volonté et un répertoire plus large
        //    continuerait de lancer n'importe lequel une fois le compteur à
        //    sec.
        $sortAVolonte = $this->sortAVolonte($instance);
        $usagesRestants = $this->usagesRestants($instance, $quete);

        if ($this->repertoireDe($instance) !== [] && ($usagesRestants > 0 || $sortAVolonte !== null)) {
            $enVue = $this->ciblesEnVue($quete, $instance, $cibles);
            $sortChoisi = $this->choisirSort($groupe, $quete, $instance, $cibles, $enVue);

            if ($usagesRestants <= 0 && $sortChoisi?->nom !== $sortAVolonte) {
                $sortChoisi = null; // compteur à sec, et ce n'est pas le sort gratuit
            }

            if ($sortChoisi !== null) {
                if ($sortChoisi->nom !== $sortAVolonte) {
                    $this->consommerUsage($instance, $quete, $sortChoisi);
                }

                $actions[] = $this->lancerSortDread($groupe, $quete, $instance, $sortChoisi, $cibles, $enVue, $acteur);

                // DOUBLE SORT (`double_sort`, Q3 tranchée le 2026-10-15 : capacité NOMMÉE par instance). La règle
                // générale « un sort par tour » ne bouge pas : seul un sorcier qui porte la capacité en lance un second,
                // et jamais le même sort.
                if ($this->doubleSortDisponible($instance, $premierTour)
                    && ($second = $this->deuxiemeSort($groupe, $quete, $instance, $cibles, $sortChoisi, $acteur)) !== null) {
                    $actions[] = $second;
                }

                return $this->fusionnerActions($actions);
            }
        }

        // 3. Capacité Invocation (monstres.capacites) : même mécanique que le
        //    sort, sbires de base, MAIS sans coûter d'usage de Dread — c'est
        //    une capacité. Elle partage le verrou 1×/rencontre du sort, sans
        //    quoi un Seigneur qui porte les deux invoquerait deux fois. Elle
        //    n'avait AUCUN lecteur jusqu'ici : deux monstres du catalogue la
        //    déclaraient et seul le sort invoquait vraiment.
        //    ⚠ Jamais AU CONTACT : un boss encerclé qui passe son tour à
        //    appeler des renforts au lieu de frapper les deux héros collés à
        //    lui est un cadeau, pas une menace. Même arbitrage que `pondre()`
        //    pour le Spawn — on engendre quand on n'a personne sous la main.
        if ($this->aCapacite($instance, 'invocation')
            && ! $instance->invocation_dread_utilisee
            && ! $this->auContact($instance, $cibles)
            && $this->assezSeulPourInvoquer($quete, $instance)) {
            $actions[] = $this->invocationCapacite($groupe, $quete, $instance, $acteur);

            return $this->fusionnerActions($actions);
        }

        // 4. Capacité Charge si hors contact mais joignable.
        if ($this->aCapacite($instance, 'charge') && $cibles->isNotEmpty()) {
            $charge = $this->tentativeCharge($groupe, $quete, $instance, $cibles, $acteur);

            if ($charge !== null) {
                $actions[] = $charge;

                return $this->fusionnerActions($actions);
            }
        }

        // Si seule la régénération a eu lieu, on la retourne seule.
        if (! empty($actions)) {
            return $this->fusionnerActions($actions);
        }

        return null; // comportement de base (approche + attaque normale)
    }

    /**
     * Fusionne plusieurs actions Dread : si une seule, la retourne telle quelle ;
     * si plusieurs (régénération + action principale), encapsule dans un payload
     * multi-actions.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return array<string, mixed>
     */
    private function fusionnerActions(array $actions): array
    {
        if (count($actions) === 1) {
            return $actions[0];
        }

        // Payload composite : première action = régénération, dernière = action principale.
        return [
            'type' => 'actions_composites',
            'actions' => $actions,
        ];
    }

    // ------------------------------------------------------------------
    // Tour d'un héros sous condition de Dread (appelé par ResolveurTour)
    // ------------------------------------------------------------------

    /**
     * Vérifie si le héros est sous condition `commande` — si oui, le moteur
     * joue à sa place et consomme la condition. Retourne l'action jouée ou null.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $allies  autres héros debout (hors ce héros)
     * @return array<string, mixed>|null
     */
    public function jouerHerosSousCommandement(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        Collection $allies,
    ): ?array {
        if (! $this->herosSousCondition($personnage, 'Commandé')) {
            return null;
        }

        // Consomme la condition Commandé (durée 1, mais on la retire immédiatement).
        $this->retirerConditionHeros($personnage, 'Commandé');

        $acteur = ['type' => 'personnage', 'id' => $personnage->id, 'nom' => $personnage->nom];

        // Cible : allié adjacent ou, à défaut, allié le plus proche.
        $cible = $this->allieAdjacentOuPlusProche($groupe, $quete, $personnage, $etat, $allies);

        if ($cible === null) {
            $payload = [
                'type' => 'commandement_sans_cible',
                'personnage' => $personnage->nom,
                'action' => 'commandement_inefficace',
            ];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        [$ciblePersonnage, $cibleEtat, $adjacent] = $cible;

        if (! $adjacent) {
            // Avancer vers l'allié le plus proche (déplacement de base, 1 pas).
            $grille = $this->grilleQuete($quete, exceptPersonnageId: $personnage->id);
            $chemin = $this->cheminVersCaseAdjacente(
                $grille,
                (int) $etat->position_x, (int) $etat->position_y,
                (int) $cibleEtat->position_x, (int) $cibleEtat->position_y,
            );

            if ($chemin !== null && count($chemin) > 0) {
                $arrivee = $chemin[0]; // 1 pas
                $etat->update(['position_x' => $arrivee['x'], 'position_y' => $arrivee['y']]);
            }

            $payload = [
                'type' => 'commandement_deplacement',
                'personnage' => $personnage->nom,
                'vers_allié' => $ciblePersonnage->nom,
                'vers' => ['x' => $etat->position_x, 'y' => $etat->position_y],
            ];
            Journal::ajouter($groupe, 'action', $payload, $acteur);

            return $payload;
        }

        // Attaquer l'allié adjacent — par LE coup du MJ sur un héros (`HerosJoueParLeMj::frapperUnHeros()`),
        // qu'*Dominate* emploie aussi : le Commandement en avait sa propre copie.
        $payload = [
            'type' => 'commandement_attaque',
            ...app(HerosJoueParLeMj::class)->frapperUnHeros($personnage, $ciblePersonnage, $cibleEtat, ['commandement' => true]),
        ];
        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    // ------------------------------------------------------------------
    // Helpers publics pour ResolveurTour / MoteurSorts
    // ------------------------------------------------------------------

    /** Le héros est-il sous la condition Commandé ? */
    public function herosSousCondition(Personnage $personnage, string $nomCondition): bool
    {
        return $personnage->conditions()
            ->where('nom', $nomCondition)
            ->exists();
    }

    /**
     * PLAFOND de dés d'attaque imposé par une condition (`des_attaque_max`).
     *
     * ⚠ Un plafond, plus un malus, depuis le passage aux cartes officielles :
     * *Fear* dit « may ONLY USE 1 Attack die », pas « −1 dé ». Le malus ne
     * coûtait qu'un dé au barbare qui en lance cinq, là où la carte le ramène
     * au dé unique de tout le monde — et la règle était DÉJÀ écrite ainsi côté
     * monstres (`InstanceMonstre::apresConditions()` fait `min($des, 1)` sur
     * `terrifie`). Les deux bords de la table disent enfin la même chose.
     *
     * Le plus BAS des plafonds l'emporte, jamais leur somme : deux conditions
     * qui disent « au plus 1 » ne disent pas « zéro ». *Esprit brisé* (Choc
     * Mental) plafonne à 0 — « This hero cannot move or attack ».
     *
     * Rend `null` quand aucune condition ne plafonne : c'est ce qui distingue
     * « pas de plafond » d'un plafond à zéro.
     */
    public function plafondDesAttaque(Personnage $personnage): ?int
    {
        $plafond = null;

        foreach ($personnage->conditions()->get() as $condition) {
            $max = data_get($condition->effet, 'des_attaque_max');

            if ($max !== null) {
                $plafond = $plafond === null ? (int) $max : min($plafond, (int) $max);
            }
        }

        return $plafond;
    }

    /**
     * Dés d'attaque SUPPLÉMENTAIRES qu'un monstre gagne contre ce héros
     * (`bonus_des_attaque_ennemie`).
     *
     * *Feux de l'Effroi* (carte *Dreadlights*) : « All monsters roll one
     * additional Attack die when attacking the affected hero. » C'est la seule
     * condition du catalogue dont l'effet profite à quelqu'un d'autre que son
     * porteur — d'où un lecteur à part, appelé du côté de l'assaillant.
     */
    public function bonusAttaqueContre(Personnage $personnage): int
    {
        $bonus = 0;

        foreach ($personnage->conditions()->get() as $condition) {
            $bonus += (int) data_get($condition->effet, 'bonus_des_attaque_ennemie', 0);
        }

        return $bonus;
    }

    /**
     * Vérifie si le monstre possède la capacité Résistance magique.
     * Utilisé par MoteurSorts pour ajouter les dés de défense.
     */
    public function bonusDefenseResistanceMagique(InstanceMonstre $instance): int
    {
        return $this->aCapacite($instance, 'resistance_magique') ? self::BONUS_RESISTANCE_MAGIQUE : 0;
    }

    // ------------------------------------------------------------------
    // Capacités
    // ------------------------------------------------------------------

    /**
     * Cette créature a-t-elle un RÉPERTOIRE de sorts de Dread (liste brute du catalogue ou archétype nommé) ?
     *
     * Lue par `ResolveurTour::jouerMonstreEveille()` pour décider qui appelle `jouerTourDread()` : le tier
     * `sous_boss`/`boss` ne suffit plus, puisque les extensions donnent la magie à des créatures de
     * tier `base` (le Cultiste du Dread, le Spectre, et Nexrael, *Against the Ogre Horde* p. 31).
     */
    public function aUnRepertoire(InstanceMonstre $instance): bool
    {
        return $instance->monstre !== null && $this->repertoireDe($instance) !== [];
    }

    /**
     * `monstres.capacites` se déclare en LISTE (`['charge']`) ou en MAP quand
     * la capacité porte des paramètres (`['spawn' => ['creature' => …]]`).
     * Les deux formes coexistent dans le catalogue : ne lire que les valeurs,
     * comme avant, rendait toute capacité paramétrée invisible à ce test —
     * c'est le piège dans lequel `spawn` était déjà tombé, et `pondre()` le
     * contournait avec un `data_get()` de son côté.
     *
     * ⚠ RELAIS depuis le 2026-10-04 : la lecture elle-même vit maintenant sur
     * {@see InstanceMonstre::aCapacite()}, pour que `MoteurDegats::infligerAMonstre()`
     * (le point de passage unique de la mort d'un monstre) puisse la lire sans
     * dépendre de CE service — qui, lui, dépend déjà de `MoteurDegats` pour les
     * dégâts aux héros. Les quinze appelants existants n'ont rien à changer.
     */
    public function aCapacite(InstanceMonstre $instance, string $capacite): bool
    {
        return $instance->aCapacite($capacite);
    }

    /**
     * Le SEUIL DE FUITE est-il atteint ? Un seul point de passage (`Mot::TYPE_FUITE` de `sortDisponible()`).
     *
     *  - Le précédent des Dread (`SEUIL_FUITE`, 25 %) : `pv < max × 0,25`, STRICT, sur la valeur RÉELLE du quart.
     *    ⚠ Corrigé le 2026-10-23 : le seuil était `max(1, ⌊max × 0,25⌋)`, c'est-à-dire TRONQUÉ avant la comparaison.
     *    Pour un corps de 4 à 7 le plancher tombait à 1, et un monstre vivant a au moins 1 PV : `pv < 1` n'est jamais
     *    vrai, la fuite ne partait JAMAIS (signalé par le chantier Witch Lord). Sur la valeur réelle, un corps de 5 à 7
     *    fuit à 1 PV, et 10 Body fuit à 2 PV (2 < 2,5). Pile au quart (4 Body à 1 PV) : pas STRICTEMENT dessous, donc
     *    pas de fuite. Un corps de 1 à 3 ne peut jamais être sous le quart en étant vivant : c'est le tiers qui le sert.
     *  - `fuit_si_affaibli` (Skulmar, Kessandria) : `pv ≤ ⌊max / 3⌋`, AU tiers, inclusif. Au tiers, le plancher est exact
     *    pour un entier (pv ≤ max/3 ⟺ pv ≤ ⌊max/3⌋).
     *    Le Seigneur Sorcier ne la porte pas : il ne fuit jamais.
     */
    public function seuilFuiteAtteint(InstanceMonstre $instance): bool
    {
        $max = (int) $instance->pvBodyMax();
        $pv = (int) $instance->pv_body;

        if ($this->aCapacite($instance, 'fuit_si_affaibli') || is_array(data_get($instance->habillage, 'profil_quete.fuite'))) {
            return $pv <= intdiv($max, 3);
        }

        return $pv < $max * self::SEUIL_FUITE;
    }

    /**
     * Le nom du sort déclaré « à volonté » pour CETTE instance, ou `null`.
     *
     * Capacité paramétrée (`['sort_a_volonte' => ['sort' => 'Boule de
     * Flammes']]`), lue au même point de passage que `aCapacite()`. Ne
     * concerne QUE la créature qui la porte — ce n'est pas une propriété du
     * sort lui-même (un Garde-mage qui connaîtrait aussi Boule de Flammes
     * resterait soumis au compteur `usages_dread` comme toute autre
     * créature).
     */
    public function sortAVolonte(InstanceMonstre $instance): ?string
    {
        $capacites = (array) ($instance->monstre->capacites ?? []);
        $parametre = $capacites['sort_a_volonte'] ?? null;

        return is_array($parametre) && is_string($parametre['sort'] ?? null) ? $parametre['sort'] : null;
    }

    /**
     * Frappe de zone : attaque TOUS les héros adjacents, un jet par cible.
     *
     * `$adjacents` : les héros que l'APPELANT a déjà reconnus au contact — la décision de
     * `ResolveurTour::heroAuContact()`, seul corps de la notion de contact (orthogonal, ou en
     * diagonale pour `attaque_diagonale` : le Bloomrot Scion « has a sweeping attack that targets
     * all heroes adjacent and diagonal to it »). Sans lui, cette méthode refaisait sa propre
     * adjacence — orthogonale seulement — et un balayage diagonal n'aurait touché personne :
     * deux copies d'une règle, dont une qui ignore la diagonale. Le repli (liste vide) passe
     * lui aussi par le point de passage (`Grille::sontAdjacentes()`), orthogonal, pour tout
     * appelant qui ne la fournit pas.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>|null  $adjacents
     * @return array<string, mixed>
     */
    public function frappeDeZone(
        Groupe $groupe,
        InstanceMonstre $instance,
        Collection $cibles,
        array $acteur,
        ?Collection $adjacents = null,
    ): array {
        $nomMonstre = $instance->nomAffiche();
        // `$quete` : lu pour le flanc du tacticien — la méthode l'utilisait sans jamais le définir.
        $quete = $instance->quete;
        $adjacents ??= $cibles->filter(function (EtatPersonnageQuete $c) use ($instance, $quete) {
            return Grille::sontAdjacentes(
                (int) $instance->position_x, (int) $instance->position_y,
                (int) $c->position_x, (int) $c->position_y,
                carte: $quete?->carte,
            );
        });

        $resultats = [];

        foreach ($adjacents as $cible) {
            $personnage = $cible->personnage;

            // Tacticien : « +1 dé contre une cible flanquée par un autre
            // monstre ». Le flanc, c'est un SECOND assaillant au contact — pas
            // le monstre qui frappe, sinon tout monstre serait son propre flanc.
            $bonusFlanc = $this->aCapacite($instance, 'tacticien')
                && $this->cibleFlanquee($quete, $instance, $cible) ? 1 : 0;

            $resultat = (new Combat($this->des))->resoudreAttaque(
                desAttaque: $instance->attaqueEffective() + $bonusFlanc,
                desDefense: $this->sorts->desDefenseHeros($personnage),
                typeDefenseur: TypeFigurine::Heros,
                pvBodyDefenseur: (int) $personnage->pv_body,
            );

            $subis = $this->degats->infligerAHeros(
                $personnage, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_MONSTRE,
                ['monstre' => $instance->nomAffiche(), 'instance_id' => (int) $instance->id],
            );
            $this->sorts->reveillerHeros($personnage);

            // Venimeux : le venin ne passe QUE si le coup a porté. Il était posé ici sans
            // être PUBLIÉ : le résultat de la cible ne disait rien de la paralysie.
            $venin = $resultat->degats > 0 && $this->appliquerVenin($instance, $personnage);

            $tombe = (int) $personnage->pv_body === 0 && $subis > 0;

            if ($tombe) {
                $cible->update(['tombe' => true]);
            }

            $resultats[] = [
                'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
                'touches' => $resultat->touches,
                'boucliers' => $resultat->boucliers,
                'degats' => $subis,
                'pv_body_apres' => (int) $personnage->pv_body,
                'cible_tombee' => $tombe,
                'venin' => $venin,
                'conditions_posees' => $venin ? [$this->conditionPosee(self::CONDITION_ENVENIME)] : [],
            ];
        }

        $payload = [
            'type' => 'frappe_de_zone',
            'monstre' => $nomMonstre,
            'resultats' => $resultats,
        ];
        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * Le sorcier peut-il lancer UN SECOND sort de Dread à ce tour ? Lecteur de la capacité `double_sort`
     * (`App\Engine\MotsClesAdversaires::DOUBLE_SORT`), testé dans les deux sens par `AdversairesNommesTest`.
     *
     * Deux formes, lues sur la même clé : une capacité NUE (Nelath, « may cast two spells in a single turn »,
     * G0053 p. 33) tient à chaque tour ; `['premier_tour' => true]` (Kavra, « On her first turn only », p. 11)
     * ne tient qu'au premier tour de Dread joué, `$premierTour`. Une quatrième forme n'existe pas : une clé
     * paramétrée sans `premier_tour` vaut la capacité nue.
     */
    public function doubleSortDisponible(InstanceMonstre $instance, bool $premierTour): bool
    {
        if (! $instance->aCapacite('double_sort')) {
            return false;
        }

        $parametre = $instance->capaciteParametree('double_sort');

        if (is_array($parametre) && ($parametre['premier_tour'] ?? false) === true) {
            return $premierTour;
        }

        return true;
    }

    /**
     * Le second sort du double sort : un AUTRE sort du répertoire, choisi par le même score que le premier, avec
     * le même verrou d'usage (un sort se paie un usage du budget, à volonté compris). `null` si rien ne se lance
     * — le premier sort reste seul, sans rien à rattraper.
     *
     * ⚠ La liste des cibles en vue est RECALCULÉE : le premier sort peut avoir déplacé le sorcier (Fuite,
     * Patinage, Repoussement), et un second sort qui viserait depuis l'ancienne case mentirait.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    private function deuxiemeSort(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        SortDread $premier,
        array $acteur,
    ): ?array {
        $instance->refresh();
        $enVue = $this->ciblesEnVue($quete, $instance, $cibles);
        $sortAVolonte = $this->sortAVolonte($instance);
        $usagesRestants = $this->usagesRestants($instance, $quete);

        $second = $this->choisirSort($groupe, $quete, $instance, $cibles, $enVue, sauf: $premier->nom);

        if ($second === null || ($usagesRestants <= 0 && $second->nom !== $sortAVolonte)) {
            return null;
        }

        if ($second->nom !== $sortAVolonte) {
            $this->consommerUsage($instance, $quete, $second);
        }

        return $this->lancerSortDread($groupe, $quete, $instance, $second, $cibles, $enVue, $acteur);
    }

    // ------------------------------------------------------------------
    // Internals — sélection du sort
    // ------------------------------------------------------------------

    /**
     * Choisit le sort de Dread le plus pertinent à lancer selon les priorités
     * documentées en tête de classe.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles  tous les héros debout
     * @param  Collection<int, EtatPersonnageQuete>  $enVue  ceux qu'il VOIT
     */
    private function choisirSort(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        Collection $enVue,
        ?string $sauf = null,
    ): ?SortDread {
        // `$sauf` : le sort déjà lancé à ce tour, qu'un double sort ne relance pas (`deuxiemeSort()`).
        $sortsDisponibles = $this->sortsDisponibles($instance, $quete)
            ->reject(fn (SortDread $s) => $sauf !== null && $s->nom === $sauf)
            ->filter(fn (SortDread $s) => $this->sortUtilisable($s, $quete, $instance, $cibles, $enVue))
            ->values();

        if ($sortsDisponibles->isEmpty()) {
            return null;
        }

        // Le meilleur SCORE l'emporte, à égalité le premier du répertoire —
        // l'ordre déclaré dans `config/archetypes_lanceurs.php` reste donc
        // lisible comme une préférence, sans être une règle rigide.
        return $sortsDisponibles
            ->sortByDesc(fn (SortDread $s) => $this->scoreSort($s, $quete, $instance, $cibles, $enVue))
            ->first();
    }

    /**
     * Le sort peut-il être lancé MAINTENANT ? Filtre dur, sans note : ce qui
     * échoue ici ne sera jamais choisi.
     *
     * ⚠ C'est le pendant de la leçon des talents (« lire par MÉCANIQUE, jamais
     * par NOM ») appliquée à la magie du MJ. `choisirSort()` reconnaissait ses
     * sept sorts par leur `nom` — « Tempête de feu », « Trait de Chaos »,
     * « Sommeil »… Avec 22 sorts au catalogue, une cascade de noms aurait fait
     * exactement ce qu'elle a fait pour les nœuds d'arbre : quinze sorts
     * seedés, jamais choisis, sans une erreur nulle part.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles  tous les héros debout
     * @param  Collection<int, EtatPersonnageQuete>  $enVue  ceux qu'il VOIT
     */
    private function sortUtilisable(
        SortDread $sort,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        Collection $enVue,
    ): bool {
        // « Not used in corridors » (Firestorm, Ice Storm) : la zone est une
        // SALLE, et un couloir n'en est pas une.
        if ((bool) data_get($sort->effet, 'hors_couloir', false) && $this->salleDuLanceur($quete, $instance) === null) {
            return false;
        }

        // Un sort EN OPPOSITION DE MIND lance « combat dice equal to their Mind Points » : un lanceur
        // dont le Mind est tombé à zéro n'en lance aucun et ne peut rien gagner — jamais choisi, sans
        // quoi il brûlerait une carte pour un jet qu'il perd d'avance.
        if (in_array(data_get($sort->effet, 'resistance'), Mot::RESISTANCES_OPPOSITION, true)
            && (int) $instance->pv_mind <= 0) {
            return false;
        }

        return match ($sort->type) {
            Mot::TYPE_DEGATS => $this->ciblesDuSort($sort, $quete, $instance, $cibles, $enVue)->isNotEmpty()
                || $this->monstresDuSort($sort, $quete, $instance)->isNotEmpty(),
            Mot::TYPE_CONTROLE => $this->ciblesDuSort($sort, $quete, $instance, $cibles, $enVue)->isNotEmpty(),
            // Un renfort ne s'appelle que si le lanceur est presque seul, et
            // jamais au contact : un boss encerclé qui siffle des sbires au
            // lieu de frapper est un cadeau, pas une menace (même arbitrage que
            // la capacité `invocation` et que `pondre()`).
            // ⚠ La RÉANIMATION échappe aux deux garde-fous de l'invocation, et
            // c'est une décision, pas un oubli. « Reanimate all defeated
            // skeletons, zombies, or mummies IN THE SAME ROOM » : il faut donc
            // que le groupe ait déjà tué là — c'est-à-dire, presque toujours,
            // qu'il soit au contact. Refuser le sort au contact et le réserver
            // au lanceur presque seul le rendrait quasi injouable, alors que sa
            // condition d'existence (des cadavres) est déjà la plus exigeante
            // du paquet. Le verrou 1×/rencontre, lui, tient : relever ses morts
            // à chaque tour rendrait toute salle impossible à nettoyer.
            // ⚠ Un SORCIER DE MORCAR (`sorts_uniques`) n'est plus bridé par le
            // verrou 1×/rencontre : son budget, qui est son répertoire entier, le
            // remplace. Deux sorts d'invocation (Summon Mummy, Call Skeletons) y
            // coexistent, et un seul verrou en aurait muselé un.
            Mot::TYPE_INVOCATION => (! $instance->invocation_dread_utilisee || $this->aCapacite($instance, 'sorts_uniques'))
                && (data_get($sort->effet, 'reanime') !== null
                    ? $this->mortsVivantsARelever($quete, $instance, $sort)->isNotEmpty()
                    : ! $this->auContact($instance, $cibles) && $this->assezSeulPourInvoquer($quete, $instance)),
            // Un soin ne se lance que s'il rend quelque chose : sans blessé, le
            // sort brûlerait un usage pour rien — le défaut que la Tempête de
            // feu avait avant que `ciblesDansZone()` ne devienne le point de
            // passage du choix comme de la résolution.
            Mot::TYPE_SOIN => $this->cibleSoin($sort, $quete, $instance) !== null,
            Mot::TYPE_FUITE => ! $instance->fuite_dread_utilisee && $this->seuilFuiteAtteint($instance),
            // Rien à ronger, pas de sort : un héros sans métal en main ni sur
            // la tête n'offre aucune prise, et brûler un usage pour un journal
            // vide est le défaut que ce filtre existe pour empêcher.
            Mot::TYPE_DESTRUCTION => $this->ciblesDuSort($sort, $quete, $instance, $cibles, $enVue)
                ->contains(fn (EtatPersonnageQuete $e) => $this->cibleDeRouille($sort, $e->personnage) !== null),
            // Gel de l'Esprit : il faut au moins un héros EN VUE qui ait
            // encore un point de Mind à perdre — un héros déjà à 0 Mind est
            // déjà tombé, le geler une seconde fois ne dirait rien de plus.
            // ⚠ DEUX sorts de Mind, deux cibles : *Mind Burst* (opposition, écart de crânes) ne se lance
            // que sur un héros qu'il ne risque pas de perdre contre (`cibleMindBurst()`).
            Mot::TYPE_MIND => data_get($sort->effet, 'resistance') === Mot::RESISTANCE_OPPOSITION_ECART
                ? $this->cibleMindBurst($instance, $enVue) !== null
                : $this->cibleMindFreeze($enVue, $sort->nom) !== null,
            // Dominate : un héros en vue À JETER contre au moins un autre héros debout.
            Mot::TYPE_DOMINATION => $this->cibleDomination($enVue, $cibles) !== null,
            // Mur de Glace : au moins une case candidate a survécu au filtre
            // d'occupation ET à l'invariant de connexité — `planMurDeGlace()`
            // est le SEUL point de passage, lu ici et repris tel quel par la
            // résolution (la leçon de la Tempête de feu, un niveau plus loin).
            Mot::TYPE_TERRAIN => $this->planMurDeGlace(
                $quete, $instance, $enVue, (int) data_get($sort->effet, 'cases_max', 4),
            ) !== [],
            // Patinage : au moins un héros en vue est atteignable par un
            // chemin qui traverse les figures ET progresse réellement (un
            // héros déjà au contact ne donne aucun chemin à parcourir).
            Mot::TYPE_DEPLACEMENT => $this->planPatinage(
                $quete, $instance, $enVue, (int) data_get($sort->effet, 'cases', 12),
            ) !== null,
            // Murs magiques (Wizards of Morcar) : deux cases libres légales,
            // calculées par `planMurMagique()` — la même que la résolution.
            Mot::TYPE_MUR_MAGIQUE => $this->planMurMagique($sort, $quete, $instance, $enVue) !== null,
            // Ouragan : un héros aligné qui BOUGERAIT réellement.
            Mot::TYPE_REPOUSSEMENT => $this->planRepoussement($quete, $instance, $enVue) !== null,
            // Oubli : un héros en vue qui connaît encore un sort à perdre.
            Mot::TYPE_OUBLI => $this->cibleOubli($quete, $enVue) !== null,
            // Un sort RÉACTIF ne se lance jamais comme action du tour : son
            // déclencheur est `reactionsALaMort()`.
            // Wizards of Morcar, Orc Warcaster et Artificer (vague 2B) : un
            // renfort de faction qui servirait quelqu'un, un état que le lanceur
            // ne porte pas déjà, un drain qui ne saigne pas plus les siens que
            // les héros — `renfortUtilisable()` & co. sont aussi lus par la
            // résolution (une règle, un point de passage).
            Mot::TYPE_RENFORT => $this->renfortUtilisable($sort, $quete, $instance, $cibles, $enVue),
            Mot::TYPE_AMELIORATION => $this->ameliorationUtilisable($sort, $instance, $enVue),
            Mot::TYPE_DRAIN => $this->figuresDuDrain($sort, $quete, $instance, $cibles)['utilisable'],
            default => false,
        };
    }

    /**
     * Note d'un sort utilisable — c'est la seule chose qui décide de l'ordre.
     *
     * L'échelle traduit l'ancienne cascade de priorités sans nommer un seul
     * sort : une zone qui prend plusieurs héros passe devant tout, puis les
     * dégâts, puis le contrôle, puis les renforts, puis le soin, et la fuite en
     * dernier — c'est une sortie, pas une attaque.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     */
    private function scoreSort(
        SortDread $sort,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        Collection $enVue,
    ): int {
        $atteints = $this->ciblesDuSort($sort, $quete, $instance, $cibles, $enVue)->count();

        return match ($sort->type) {
            // +40 par héros au-delà du premier : c'est ce qui fait qu'une Nuée
            // d'Effroi sur trois héros passe devant une Boule de Flammes sur un.
            Mot::TYPE_DEGATS => 100 + 40 * max(0, $atteints - 1),
            Mot::TYPE_CONTROLE => 80 + 40 * max(0, $atteints - 1),
            Mot::TYPE_INVOCATION => 60,
            Mot::TYPE_SOIN => 40,
            // Entre les dégâts et le contrôle : détruire une arme ne fait pas
            // tomber un héros ce tour-ci, mais l'ampute pour tout le reste de
            // la campagne — c'est la seule chose de ce paquet qui ne se répare
            // pas.
            Mot::TYPE_DESTRUCTION => 90,
            // Juste sous les dégâts à cible unique (100) : Gel de l'Esprit
            // peut faire tomber un héros d'un coup, exactement comme un coup
            // mortel — mais c'est une cible unique, sans le bonus de zone des
            // dégâts.
            Mot::TYPE_MIND => 95,
            // Dominate : entre le Gel de l'Esprit / Mind Burst (95) et le contrôle (80) — un héros qui
            // frappe ses compagnons vaut plus qu'un héros gelé, moins qu'une perte de Mind qui peut tout
            // changer. C'est une POLITIQUE nôtre (aucune carte ne dit quel sort Zargon choisit).
            Mot::TYPE_DOMINATION => 85,
            // Entre l'invocation (60) et le soin (40) : un outil défensif qui
            // ralentit la poursuite sans blesser ni soigner personne.
            Mot::TYPE_TERRAIN => 50,
            // Juste sous le Mur de Glace : un pur repositionnement, utile
            // mais moins immédiatement rentable qu'un obstacle qui protège
            // tout de suite.
            Mot::TYPE_DEPLACEMENT => 45,
            // Une créature qui DOIT fuir (`fuit_si_affaibli`, « should try to escape ») passe devant tout autre
            // sort une fois au seuil ; la Fuite du précédent des 25 % reste en dernier, comme elle l'a toujours été.
            Mot::TYPE_FUITE => $this->aCapacite($instance, 'fuit_si_affaibli') ? 1000 : 10,
            // Un mur ne blesse pas : entre l'invocation (60) et le terrain (50).
            Mot::TYPE_MUR_MAGIQUE => 55,
            // Un renfort de faction vaut un cran de plus que l'invocation (60) :
            // il rend plus dangereux ce qui est déjà sur la table. Une
            // amélioration de soi (55) passe après — elle ne sert qu'à tenir. Le
            // drain frappe, donc juste sous les dégâts à cible unique.
            Mot::TYPE_RENFORT => 70,
            Mot::TYPE_AMELIORATION => 56,
            Mot::TYPE_DRAIN => 90,
            // L'ouragan déplace sans blesser, l'oubli ampute pour la quête :
            // sous le contrôle (80), au-dessus de l'invocation (60).
            Mot::TYPE_REPOUSSEMENT => 65,
            Mot::TYPE_OUBLI => 70,
            default => 0,
        };
    }

    /**
     * Héros que le lanceur VOIT — même règle et même filtre que les sorts des
     * héros (`MoteurSorts::filtrerLigneDeVue()`) : figures interposées
     * bloquantes, mobilier opaque bloquant, murs et portes closes bloquants.
     * Le lanceur ne se bloque pas lui-même (`exceptInstanceId`).
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return Collection<int, EtatPersonnageQuete>
     */
    private function ciblesEnVue(Quete $quete, InstanceMonstre $instance, Collection $cibles): Collection
    {
        if ($instance->position_x === null) {
            return $cibles;
        }

        $grille = FabriqueGrille::pour($quete, exceptInstanceId: $instance->id);
        // Depuis N'IMPORTE quelle case du lanceur (2026-11-05) : un Bloomrot Scion de 4×4 voit ce que voit l'une de
        // ses seize cases, pas seulement son ancre (`InstanceMonstre::cases()`). Pour une case, c'est l'ancre seule.
        $siennes = $instance->cases();

        return $cibles->filter(fn (EtatPersonnageQuete $c) => $c->position_x !== null
            && collect($siennes)->contains(fn (array $case) => $grille->ligneDeVue(
                $case['x'], $case['y'], (int) $c->position_x, (int) $c->position_y, figuresBloquent: true,
            )))->values();
    }

    /**
     * Index de la salle du lanceur, ou `null` s'il est en couloir.
     * Passe par `App\Partie\Salles`, seul point de passage du projet pour
     * « quelle salle contient cette case ? ».
     */
    private function salleDuLanceur(Quete $quete, InstanceMonstre $instance): ?int
    {
        $salles = (array) ($quete->carte?->grille['salles'] ?? []);

        return Salles::indexDe($salles, (int) $instance->position_x, (int) $instance->position_y);
    }

    /**
     * Les cases que balaie un sort — SEUL point de passage, lu par le choix du
     * sort ET par sa résolution.
     *
     * C'est la leçon de la Tempête de feu, qui était choisie sur le nombre de
     * héros DEBOUT DANS LA QUÊTE alors qu'elle ne brûlait que cinq cases :
     * l'usage partait, le journal annonçait une tempête, personne n'était
     * touché. Deux lectures de la même zone finissent toujours par diverger.
     *
     * Rend une liste vide pour un sort à cible unique (`zone` absente) : la
     * zone n'est pas « toute la carte », elle n'existe simplement pas.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return list<array{x: int, y: int}>
     */
    private function casesDeZone(
        SortDread $sort,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
    ): array {
        $zone = (string) data_get($sort->effet, 'zone', Mot::ZONE_CIBLE);
        $cx = (int) $instance->position_x;
        $cy = (int) $instance->position_y;

        return match ($zone) {
            // « adjacent to the spellcaster (though NOT DIAGONALLY adjacent) » :
            // les quatre orthogonales, la parenthèse de la carte de *Chill*
            // étant précisément ce qui la distingue d'un contact ordinaire.
            Mot::ZONE_CONTACT => ZonesDeSort::contact($cx, $cy),
            Mot::ZONE_SALLE => $this->casesDeLaSalle($quete, $instance),
            // « in the same room OR CORRIDOR » : un couloir n'a pas d'index de
            // salle, d'où un mot distinct — sans lui, la Nuée d'Effroi ne
            // fonctionnerait nulle part hors des salles, ce que sa carte
            // autorise expressément.
            Mot::ZONE_SALLE_OU_COULOIR => $this->casesDeSalleOuCouloir($quete, $instance),
            Mot::ZONE_CARRE_2X2 => $this->meilleurCarre($quete, $instance, $cibles),
            Mot::ZONE_RAYON => $this->meilleurRayonDetail($sort, $quete, $instance, $cibles)['cases'],
            default => [],
        };
    }

    /**
     * « The same room OR CORRIDOR » : la salle de la créature, ou — si elle est en couloir — son
     * couloir. UN corps pour la Nuée d'Effroi (`ZONE_SALLE_OU_COULOIR`) ET pour le Souffle du
     * Construit du Golem de Forge (« all heroes located in the same room or corridor »,
     * `AdversairesDelthrak::souffle()`) : deux copies de « même zone » ne tiendraient pas ensemble.
     *
     * @return list<array{x: int, y: int}>
     */
    public function casesDeSalleOuCouloir(Quete $quete, InstanceMonstre $instance): array
    {
        return $this->salleDuLanceur($quete, $instance) === null
            ? $this->casesDuCouloir($quete, $instance)
            : $this->casesDeLaSalle($quete, $instance);
    }

    /**
     * Les héros de `$cibles` dont la case est dans `$cases` — la lecture que le Souffle du
     * Construit partage avec les sorts de zone (`ZonesDeSort::herosSur()`, la géométrie commune).
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  list<array{x: int, y: int}>  $cases
     * @return \Illuminate\Support\Collection<int, EtatPersonnageQuete>
     */
    public function herosDansLesCases(Collection $cibles, array $cases): \Illuminate\Support\Collection
    {
        return ZonesDeSort::herosSur($cibles, $cases);
    }

    /**
     * Toutes les cases de la salle du lanceur.
     *
     * @return list<array{x: int, y: int}>
     */
    public function casesDeLaSalle(Quete $quete, InstanceMonstre $instance): array
    {
        $salles = (array) ($quete->carte?->grille['salles'] ?? []);
        $index = $this->salleDuLanceur($quete, $instance);

        if ($index === null || ! isset($salles[$index])) {
            return [];
        }

        // Toutes ses cases, la partie en L d'une salle de plateau construit comprise (`Salles::cases()`).
        return Salles::cases($salles[$index]);
    }

    /**
     * Le COULOIR du lanceur : la coulée de cases hors salle qui communiquent
     * avec la sienne, portes closes exclues.
     *
     * ⚠ Un couloir n'a pas d'identifiant dans la grille — seules les salles
     * sont des rectangles nommés. « Le même couloir » se calcule donc, par
     * propagation sur les cases sans index de salle. S'arrêter à une porte
     * close est ce qui empêche la Nuée d'Effroi de traverser tout l'étage par
     * les corridors.
     *
     * @return list<array{x: int, y: int}>
     */
    private function casesDuCouloir(Quete $quete, InstanceMonstre $instance): array
    {
        // Point de passage unique de « le même couloir » : `Salles::couloirDe()` (partagé avec le fardeau du talisman).
        return Salles::couloirDe(
            (array) ($quete->carte?->grille['salles'] ?? []),
            $this->grilleQuete($quete),
            (int) $instance->position_x,
            (int) $instance->position_y,
        );
    }

    /**
     * Le carré 2×2 qui couvre le PLUS de héros (*Ice Storm*, « an area 2 squares
     * wide by 2 squares long »).
     *
     * La carte laisse Zargon poser la zone où il veut : on la pose donc au
     * mieux, dans la salle du lanceur — le sort étant interdit en couloir, il
     * n'y a pas d'autre terrain à considérer. Aucun héros dans la salle rend
     * une liste vide, et le sort n'est alors pas retenu par `sortUtilisable()`.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return list<array{x: int, y: int}>
     */
    private function meilleurCarre(Quete $quete, InstanceMonstre $instance, Collection $cibles): array
    {
        $salle = $this->casesDeLaSalle($quete, $instance);

        if ($salle === []) {
            return [];
        }

        $meilleur = [];
        $meilleurCompte = -1;

        foreach ($salle as $coin) {
            $carre = ZonesDeSort::carre($coin['x'], $coin['y']);

            $compte = ZonesDeSort::herosSur($cibles, $carre)->count();

            if ($compte > $meilleurCompte) {
                $meilleurCompte = $compte;
                $meilleur = $carre;
            }
        }

        return $meilleurCompte > 0 ? $meilleur : [];
    }

    /**
     * La ligne du rayon qui touche le plus de héros, ET le mur magique qui
     * l'arrête s'il y en a un.
     *
     * Deux familles de rayons y passent. *Lightning Bolt* (« straight, diagonal
     * […] until it strikes a wall ») garde les huit directions et ne connaît que
     * les murs de pierre. *Lightning Strike* et *Earthquake* des Sorciers de
     * Morcar portent `rayon_orthogonal` (4 directions) et `portee_rayon` (6
     * cases) — et SEULS ces deux-là rencontrent un mur magique : « If a
     * Lightning Strike or Earthquake meets a magical wall, both spells are
     * cancelled, and the pieces are removed from the board. However, all
     * characters in squares between the Sorcerer and the Magical Barrier are
     * still affected before the spells are cancelled » (carton p. 10). La ligne
     * est donc COUPÉE avant le mur (les cases d'avant sont frappées), et le mur
     * est rendu pour que la résolution le retire.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return array{cases: list<array{x: int, y: int}>, mur: ?int}
     */
    private function meilleurRayonDetail(SortDread $sort, Quete $quete, InstanceMonstre $instance, Collection $cibles): array
    {
        $grille = $this->grilleQuete($quete);
        $x = (int) $instance->position_x;
        $y = (int) $instance->position_y;
        $orthogonal = (bool) data_get($sort->effet, 'rayon_orthogonal', false);
        $portee = data_get($sort->effet, 'portee_rayon');
        $meilleur = ['cases' => [], 'mur' => null];
        $meilleurCompte = 0;

        foreach (Rayon::DIRECTIONS as $direction => [$dx, $dy]) {
            if ($orthogonal && $dx !== 0 && $dy !== 0) {
                continue;
            }

            $ligne = Rayon::cases($grille, $x, $y, (string) $direction);
            $mur = null;

            if ($portee !== null) {
                $coupee = [];

                foreach ($ligne as $i => $case) {
                    if ($i >= (int) $portee) {
                        break;
                    }

                    $murIci = $quete->carte === null
                        ? null
                        : app(MoteurMobilier::class)->murMagiqueSur($quete->carte, $case['x'], $case['y']);

                    if ($murIci !== null) {
                        $mur = $murIci;

                        break;
                    }

                    $coupee[] = $case;
                }

                $ligne = $coupee;
            }

            $compte = ZonesDeSort::herosSur($cibles, $ligne)->count();

            if ($compte > $meilleurCompte) {
                $meilleurCompte = $compte;
                $meilleur = ['cases' => $ligne, 'mur' => $mur];
            }
        }

        return $meilleur;
    }

    /**
     * Les héros qu'un sort atteindra — SEUL point de passage du choix ET de la
     * résolution, pour les zones comme pour les cibles uniques.
     *
     * ⚠ Une zone se lit sur `$cibles` (tous les héros debout) et non sur
     * `$enVue` : la carte de *Firestorm* dit « all heroes in the same room »,
     * pas « tous ceux que le lanceur voit ». Un feu qui remplit la pièce
     * n'épargne pas celui qui se tient derrière une armoire. Un sort à cible
     * unique, lui, exige la vue — comme tous les sorts du jeu depuis que la
     * règle vaut des deux côtés de la table.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @return \Illuminate\Support\Collection<int, EtatPersonnageQuete>
     */
    private function ciblesDuSort(
        SortDread $sort,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        Collection $enVue,
    ): \Illuminate\Support\Collection {
        $zone = (string) data_get($sort->effet, 'zone', Mot::ZONE_CIBLE);

        if (in_array($zone, Mot::ZONES_MULTIPLES, true) || $zone === Mot::ZONE_CONTACT) {
            $atteints = ZonesDeSort::herosSur($cibles, $this->casesDeZone($sort, $quete, $instance, $cibles));

            // Un sort de contrôle ne vise pas ceux qui portent déjà sa
            // condition : la Nuée d'Effroi relancée sur une salle entièrement
            // paralysée brûlerait un usage pour rien.
            if ($sort->type === Mot::TYPE_CONTROLE) {
                $condition = (string) data_get($sort->effet, 'condition_appliquee', 'Étourdi');
                $atteints = $atteints
                    ->reject(fn (EtatPersonnageQuete $e) => $this->herosSousCondition($e->personnage, $condition))
                    ->values();
            }

            return $atteints;
        }

        // *Spirit of Vengeance* : « any one character on the board » — le seul
        // sort qui ignore la ligne de vue du lanceur (`sans_ligne_de_vue`) ; tous
        // les autres, héros comme MJ, la respectent.
        $vivier = (bool) data_get($sort->effet, 'sans_ligne_de_vue', false) ? $cibles : $enVue;

        $cible = match ($sort->type) {
            Mot::TYPE_CONTROLE => $this->cibleControle($sort, $enVue),
            Mot::TYPE_DOMINATION => $this->cibleDomination($enVue, $cibles),
            default => $this->cibleOffensive($instance, $vivier),
        };

        return $cible === null ? collect() : collect([$cible]);
    }

    /**
     * Les MONSTRES qu'un sort de zone attrape au passage (`touche_monstres`).
     *
     * Trois cartes le disent expressément — *Firestorm*, *Lightning Bolt*,
     * *Ice Storm* frappent « all heroes OR MONSTERS » —, et *Firestorm* ajoute
     * « the spellcaster is unaffected », d'où `epargne_lanceur`. C'est le seul
     * tir ami du côté du MJ, et il est aussi délibéré que le nôtre (doc 02 §5).
     *
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    private function monstresDuSort(SortDread $sort, Quete $quete, InstanceMonstre $instance): \Illuminate\Support\Collection
    {
        if (! (bool) data_get($sort->effet, 'touche_monstres', false)) {
            return collect();
        }

        $cases = $this->casesDeZone($sort, $quete, $instance, $quete->etatsPersonnages()->get());

        if ($cases === []) {
            return collect();
        }

        $epargneLanceur = (bool) data_get($sort->effet, 'epargne_lanceur', false);

        // Une figure est dans la zone dès qu'UNE de ses cases y est : la géométrie commune (`ZonesDeSort::monstresSur()`,
        // 2026-11-05 — l'ancre seule laissait hors de la zone une figure de deux cases dont seule la tête y était).
        return ZonesDeSort::monstresSur(
            $quete->instancesMonstres()->where('etat', 'actif')->with('monstre')->get(),
            $cases,
        )
            ->filter(fn (InstanceMonstre $m) => ! ($epargneLanceur && $m->id === $instance->id)
                // « immune to all spell effects » (Guardian Effigy) : la zone passe sans l'atteindre.
                && ! $m->monstre->immuniseAuxSorts())
            ->values();
    }

    /**
     * La SECONDE CHANCE du talent `annuler_effet_magique` (Contresort du magicien et du warlock, Verbe
     * ancien du druide) : un jet de Mind indépendant qui annule l'effet magique avant qu'il ne soit posé.
     * Point de passage UNIQUE des sorts de contrôle et de *Dominate* — rend `null` quand le héros n'a pas
     * le talent, sinon `{reussi, faces}`, et ANNONCE le talent quand il joue.
     *
     * @return array{reussi: bool, faces: list<string>}|null
     */
    private function tenterContresort(Personnage $personnage): ?array
    {
        $noeudContresort = $this->talents->noeud($personnage, 'annuler_effet_magique');

        if ($noeudContresort === null) {
            return null;
        }

        $mindHeros = $this->sorts->desResistanceMentale($personnage);
        // Mode classique (lot E2, *First Light* q. 10) : la relance de l'Esprit, une fois par quête, sur un échec.
        $jetContresort = app(\App\Partie\Classique\RelanceEsprit::class)->lancer($personnage, fn () => (new SortMental($this->des))->resoudre($mindHeros), fn ($j) => $j->effetApplique());
        $contresort = [
            'reussi' => ! $jetContresort->effetApplique(),
            'faces' => array_map(fn ($f) => $f->value, $jetContresort->faces),
        ];

        if ($contresort['reussi']) {
            // Un talent qui s'active tout seul se VOIT (2026-09-25) :
            // sans cette annonce, la ligne générique du fil disait
            // « X résiste à <sort> » — vrai, mais indiscernable d'une
            // résistance de Mind ordinaire. Le joueur ne savait jamais
            // que Contresort venait de jouer sa SECONDE chance.
            $this->annonces->annoncer($personnage, $noeudContresort, 'annule un effet magique');
        }

        return $contresort;
    }

    /**
     * Cible d'un sort de contrôle À CIBLE UNIQUE : le héros au Mind le plus
     * FAIBLE qui ne porte pas déjà la condition posée par ce sort.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     */
    private function cibleControle(SortDread $sort, Collection $cibles): ?EtatPersonnageQuete
    {
        $condition = (string) data_get($sort->effet, 'condition_appliquee', 'Étourdi');

        // ⚠ Un sort EN OPPOSITION (*Mind Lock*) joue le Mind POSSÉDÉ — la jauge, qui est le nombre de dés que
        // le héros lancera —, les autres sorts de contrôle l'attribut (leur rupture, elle, lit déjà la jauge).
        $opposition = in_array(data_get($sort->effet, 'resistance'), Mot::RESISTANCES_OPPOSITION, true);

        return $cibles
            ->filter(fn (EtatPersonnageQuete $e) => ! $this->herosSousCondition($e->personnage, $condition))
            ->sortBy(fn (EtatPersonnageQuete $e) => $opposition
                ? (int) $e->personnage->pv_mind
                : (int) $e->personnage->attribut_mind)
            ->first();
    }

    /**
     * Cible d'un sort de dégâts à cible unique : le héros le PLUS PROCHE,
     * départagé par les PV les plus bas.
     *
     * ⚠ UNE seule closure, qui rend un couple. `sortBy([$f, $g])` prend chaque
     * callable pour un COMPARATEUR appelé `$f($a, $b)`, pas pour un extracteur
     * de clé : une closure à un paramètre y rend alors la distance de `$a`
     * comme résultat de comparaison, et l'ordre part en vrille sans la moindre
     * erreur. Constaté en partie réelle le 2026-09-02 — le boss visait le héros
     * le PLUS LOIN.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     */
    private function cibleOffensive(InstanceMonstre $instance, Collection $cibles): ?EtatPersonnageQuete
    {
        return $cibles
            ->sortBy(fn (EtatPersonnageQuete $e) => [
                $this->distance($instance, $e),
                (int) $e->personnage->pv_body,
            ])
            ->first();
    }

    /**
     * Cible d'un sort de SOIN : le monstre le plus blessé — le lanceur compris,
     * « to the spellcaster or any one monster ».
     *
     * ⚠ `null` quand personne n'a perdu un seul PV : un soin qui ne rend rien
     * dépenserait un usage pour un journal vide.
     */
    private function cibleSoin(SortDread $sort, Quete $quete, InstanceMonstre $instance): ?InstanceMonstre
    {
        $candidats = $quete->instancesMonstres()->where('etat', 'actif')->with('monstre')->get();

        // « any monster WITHIN THE SPELLCASTER'S LINE OF SIGHT » (Restore
        // Dread). *Soothe* ne le dit pas — sa cible est donc libre.
        if ((bool) data_get($sort->effet, 'ligne_de_vue', false) && $instance->position_x !== null) {
            $grille = $this->grilleQuete($quete, exceptInstanceId: $instance->id);
            $candidats = $candidats->filter(fn (InstanceMonstre $m) => $m->id === $instance->id
                || ($m->position_x !== null && $grille->ligneDeVue(
                    (int) $instance->position_x, (int) $instance->position_y,
                    (int) $m->position_x, (int) $m->position_y, figuresBloquent: true,
                )));
        }

        return $candidats
            // « immune to all spell effects » : un soin est un effet de sort comme un autre.
            ->reject(fn (InstanceMonstre $m) => $m->monstre->immuniseAuxSorts())
            ->filter(fn (InstanceMonstre $m) => (int) $m->pv_body < (int) $m->pvBodyMax())
            ->sortBy(fn (InstanceMonstre $m) => (int) $m->pv_body)
            ->first();
    }

    /**
     * Les morts-vivants VAINCUS que la *Réanimation* peut relever : « all
     * defeated skeletons, zombies, or mummies in the same room as the
     * spellcaster ».
     *
     * ⚠ Le nom lu est `monstres.nom_base`, le nom du CATALOGUE — jamais celui
     * que l'IA a posé dessus. Même précaution que l'eau bénite et que les deux
     * clés « contre » des artefacts : un « Noyé de Gorrim » reste un zombie.
     *
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    private function mortsVivantsARelever(Quete $quete, InstanceMonstre $instance, SortDread $sort): \Illuminate\Support\Collection
    {
        $noms = (array) data_get($sort->effet, 'reanime', []);

        if ($noms === []) {
            return collect();
        }

        $salles = (array) ($quete->carte?->grille['salles'] ?? []);
        $salle = $this->salleDuLanceur($quete, $instance);

        return $quete->instancesMonstres()->where('etat', '!=', 'actif')->with('monstre')->get()
            ->filter(function (InstanceMonstre $m) use ($noms, $salles, $salle) {
                if (! in_array($m->monstre?->nom_base, $noms, true) || $m->position_x === null) {
                    return false;
                }

                return Salles::indexDe($salles, (int) $m->position_x, (int) $m->position_y) === $salle;
            })
            ->values();
    }

    /**
     * Un héros est-il au contact ? MÊME notion qu'ailleurs dans le moteur —
     * Orthogonal strict : le point de passage `Grille::sontAdjacentes()`.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     */
    private function auContact(InstanceMonstre $instance, Collection $cibles): bool
    {
        // Par TOUTE l'emprise (`InstanceMonstre::touche()`, qui passe par `Grille::sontAdjacentes()`).
        return $cibles->contains(fn (EtatPersonnageQuete $c) => $c->position_x !== null
            && $instance->touche((int) $c->position_x, (int) $c->position_y));
    }

    /** Distance de Manhattan entre une créature et un héros — depuis la case de la créature la plus proche du héros. */
    private function distance(InstanceMonstre $instance, EtatPersonnageQuete $cible): int
    {
        return (int) collect($instance->cases())
            ->map(fn (array $case) => abs($case['x'] - (int) $cible->position_x) + abs($case['y'] - (int) $cible->position_y))
            ->min();
    }

    /** L'invocation ne se déclenche que si le lanceur est presque seul (≤ 1 autre monstre actif). */
    private function assezSeulPourInvoquer(Quete $quete, InstanceMonstre $instance): bool
    {
        return $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->whereKeyNot($instance->id)
            ->count() <= 1;
    }

    /**
     * Sorts de Dread disponibles pour cette instance : ceux du répertoire,
     * matchés dans le catalogue SortDread, PUIS filtrés sur le palier.
     *
     * `palier` est un tier MINIMUM (doc 09 §4) et n'avait jusqu'ici aucun
     * lecteur : un sous-boss pouvait lancer les sorts vilains réservés au boss
     * final. Le filtre est aussi ce qui fait vivre les archétypes nommés — le
     * répertoire sert au sous-boss comme au boss, et c'est le palier du porteur qui
     * décide de ce qu'il en tire.
     *
     * @return \Illuminate\Support\Collection<int, SortDread>
     */
    /**
     * Les sorts de Dread que ce Sorcier peut ENCORE lancer — répertoire moins
     * ce que la quête a déjà fait oublier (*Unlearn*, 2026-10-08, `OubliSorts`).
     * Un répertoire vide (monstre non lanceur) rend une liste vide.
     *
     * @return list<string>
     */
    public function sortsOubliables(InstanceMonstre $instance, Quete $quete): array
    {
        $oublies = app(OubliSorts::class)->oublies($quete, OubliSorts::CIBLE_INSTANCE, (int) $instance->id, OubliSorts::SOURCE_DREAD);

        return array_values(array_diff($this->repertoireDe($instance), $oublies));
    }

    /**
     * Les noms que cette figure peut encore LANCER : son répertoire moins ce que la
     * quête lui a fait oublier (`Unlearn`) ET moins ce qu'elle a épuisé. Chaque sort ne
     * part qu'une fois par quête, pour TOUTE figure (règle générale, 2026-10-31 : F9907
     * p. 4, F6646 p. 4, FL p. 6), sauf le nombre que le livret écrit (`lancersPermis()`)
     * et sauf le sort « à volonté » (`sortAVolonte()`), qui ne s'épuise jamais. Une
     * réserve de cartes n'a pas ce compteur : sa réserve EST son budget. Distinct de
     * {@see self::sortsOubliables()} : un sort épuisé ne se lance plus, mais on peut
     * encore le faire OUBLIER (la carte héros ne le sait pas).
     *
     * @return list<string>
     */
    private function sortsLancables(InstanceMonstre $instance, Quete $quete): array
    {
        $noms = $this->sortsOubliables($instance, $quete);

        // Un sorcier à RÉSERVE DE CARTES : un sort dont la dernière carte a quitté la main (défaussée, ou prêtée à
        // un héros gelé) ne se lance plus. Pas de compteur de la règle générale ici : la réserve EST le budget.
        if (CartesDread::aUneReserve($instance)) {
            return array_values(array_filter($noms, fn (string $nom) => CartesDread::restantes($instance, $nom) > 0));
        }

        $lances = array_count_values((array) ($instance->sorts_dread_lances ?? []));
        $aVolonte = $this->sortAVolonte($instance);

        return array_values(array_filter(
            $noms,
            fn (string $nom) => $nom === $aVolonte || ($lances[$nom] ?? 0) < $this->lancersPermis($instance, $nom),
        ));
    }

    private function sortsDisponibles(InstanceMonstre $instance, Quete $quete): \Illuminate\Support\Collection
    {
        // Un sort OUBLIÉ pour la quête (Unlearn) n'est plus dans le répertoire
        // du Sorcier, et ne se tire donc plus — nulle part, jamais.
        $noms = $this->sortsLancables($instance, $quete);

        if (empty($noms)) {
            return collect();
        }

        // Le RANG du lanceur se lit sur la fiche de RÉFÉRENCE (l'origine d'une forme de pioche) : une forme
        // générique de tier base ne doit pas rétrograder Nuée d'Effroi (palier boss) que Qwindrak lance « in all forms ».
        $rangLanceur = self::RANG_PALIER[$instance->ligneDeReference()->tier ?? 'base'] ?? 0;

        // ⚠ Un SORCIER DE MORCAR (`sorts_uniques`) ignore le filtre par palier
        // (2026-10-08, vague 2C). Quatre des cinq sont `sous_boss` — le livret
        // en fait les « lieutenants » de Morcar, un par quête, et seule la
        // Gardienne (Artificière) ferme la campagne — or « each Sorcerer
        // starts with a full set of six spells » (G1504 p. 10) : le palier est
        // un minimum pour les lanceurs GÉNÉRIQUES, pas une restriction de la
        // carte d'un sorcier nommé. Sans cela, rétrograder le Haut mage lui
        // aurait retiré *Fuite* (palier boss) et le Mage de guerre *Esprit de
        // vengeance* et *Orque berserker*, alors que `usages_dread` lui en
        // compte six.
        // ⚠ `repertoire_complet` (Kessandria, Skulmar : répertoire donné entier par le livret) lève le palier ; la
        // règle « un sort par quête » vaut pour lui comme pour toute figure (`sortsLancables()`) — voir
        // `MotsClesAdversaires::REPERTOIRE_COMPLET`.
        if ($this->aCapacite($instance, 'sorts_uniques') || $this->aCapacite($instance, 'repertoire_complet')
            || self::sortsDeLAuteur($instance) !== null) {
            $rangLanceur = max(self::RANG_PALIER);
        }

        // ⚠ L'ORDRE est celui du RÉPERTOIRE, pas celui des id en base. Le
        // `whereIn` rendait les sorts dans l'ordre du catalogue, si bien que la
        // préférence déclarée dans `config/archetypes_lanceurs.php` ne
        // gouvernait rien — et deux sorts à égalité de score (deux frappes sur
        // un seul héros, par exemple) se départageaient sur un ordre
        // d'insertion que personne ne lit.
        $rang = array_flip($noms);

        return SortDread::whereIn('nom', $noms)->get()
            ->filter(fn (SortDread $s) => (self::RANG_PALIER[$s->palier] ?? 0) <= $rangLanceur)
            ->keyBy('nom')
            ->sortBy(fn (SortDread $s) => $rang[$s->nom] ?? PHP_INT_MAX)
            ->values();
    }

    /**
     * LE RÉPERTOIRE de sorts de Dread d'UNE FIGURE — le point de passage unique (2026-10-22).
     *
     * Ce que la figure emporte de sa FICHE D'ORIGINE (`ligneDeReference()` : Qwindrak, pour ses formes de pioche)
     * et ce que sa propre fiche ajoute (le Dragon garde sa Boule de Flammes à volonté). Sans origine, c'est la
     * simple fiche, comme avant. Dédoublonné : l'origine elle-même ne se compte pas deux fois.
     *
     * @return list<string>
     */
    public function repertoireDe(InstanceMonstre $instance): array
    {
        // PROFIL D'AUTEUR (mode classique, lot E1) : « Vilor knows the following Dread spells » (F5815 p. 12) — la liste
        // de l'auteur REMPLACE le répertoire de la fiche.
        $deLAuteur = self::sortsDeLAuteur($instance);
        if ($deLAuteur !== null) {
            return $deLAuteur;
        }

        return array_values(array_unique([
            ...$this->repertoireSorts($instance->ligneDeReference()),
            ...$this->repertoireSorts($instance->monstre),
        ]));
    }

    /**
     * Les sorts de Dread que le PROFIL D'AUTEUR donne à la figure (`habillage.profil_quete.sorts_dread`, des noms), ou
     * `null` sans profil. Le budget est leur nombre et le palier ne les filtre pas : un sort écrit par le livret pour
     * CETTE figure se lance, comme ceux d'un sorcier nommé.
     *
     * @return ?list<string>
     */
    public static function sortsDeLAuteur(InstanceMonstre $instance): ?array
    {
        $sorts = data_get($instance->habillage, 'profil_quete.sorts_dread');

        return is_array($sorts) ? array_values(array_unique(array_map('strval', $sorts))) : null;
    }

    /**
     * Répertoire de sorts de Dread d'un monstre (3.8) : si un archétype lanceur
     * nommé est défini ET connu de config/archetypes_lanceurs.php, on prend son
     * répertoire COMPLET ; sinon la liste per-monstre `sorts_dread` du catalogue.
     * Lecture PAR FICHE : c'est {@see self::repertoireDe()} qui décide de la figure.
     *
     * @return list<string>
     */
    private function repertoireSorts(Monstre $monstre): array
    {
        $archetype = $monstre->archetype_lanceur;

        if (is_string($archetype) && $archetype !== '') {
            $sorts = config("archetypes_lanceurs.{$archetype}.sorts");
            if (is_array($sorts) && $sorts !== []) {
                return array_values($sorts);
            }
        }

        return array_values((array) ($monstre->sorts_dread ?? []));
    }

    // ------------------------------------------------------------------
    // Internals — lancement des sorts
    // ------------------------------------------------------------------

    /**
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function lancerSortDread(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        Collection $enVue,
        array $acteur,
    ): array {
        // ⚠ Dégâts et contrôle visent `$enVue` pour une cible unique et
        // `$cibles` pour une zone (`ciblesDuSort()` tranche) ; la Fuite raisonne
        // sur `$cibles` : se téléporter loin des seuls héros VISIBLES
        // reviendrait à sauter dans les bras de celui qu'un mur masquait.
        return match ($sort->type) {
            Mot::TYPE_DEGATS => $this->sortDreadDegats($groupe, $quete, $instance, $sort, $cibles, $enVue, $acteur),
            Mot::TYPE_CONTROLE => $this->sortDreadControle($groupe, $quete, $instance, $sort, $cibles, $enVue, $acteur),
            Mot::TYPE_INVOCATION => data_get($sort->effet, 'reanime') !== null
                ? $this->sortDreadReanimation($groupe, $quete, $instance, $sort, $acteur)
                : $this->sortDreadInvocation($groupe, $quete, $instance, $sort, $acteur, $cibles),
            Mot::TYPE_SOIN => $this->sortDreadSoin($groupe, $quete, $instance, $sort, $acteur),
            Mot::TYPE_FUITE => $this->sortDreadFuite($groupe, $quete, $instance, $sort, $cibles, $acteur),
            Mot::TYPE_DESTRUCTION => $this->sortDreadDestruction($groupe, $quete, $instance, $sort, $cibles, $enVue, $acteur),
            Mot::TYPE_MIND => $this->sortDreadMind($groupe, $instance, $sort, $enVue, $acteur),
            Mot::TYPE_DOMINATION => $this->sortDreadDomination($groupe, $quete, $instance, $sort, $cibles, $enVue, $acteur),
            Mot::TYPE_TERRAIN => $this->sortDreadMurDeGlace($groupe, $quete, $instance, $sort, $enVue, $acteur),
            Mot::TYPE_DEPLACEMENT => $this->sortDreadPatinage($groupe, $quete, $instance, $sort, $enVue, $acteur),
            Mot::TYPE_MUR_MAGIQUE => $this->sortDreadMurMagique($groupe, $quete, $instance, $sort, $enVue, $acteur),
            Mot::TYPE_REPOUSSEMENT => $this->sortDreadRepoussement($groupe, $quete, $instance, $sort, $enVue, $acteur),
            Mot::TYPE_OUBLI => $this->sortDreadOubli($groupe, $quete, $instance, $sort, $enVue, $acteur),
            Mot::TYPE_RENFORT => $this->sortDreadRenfort($groupe, $quete, $instance, $sort, $cibles, $enVue, $acteur),
            Mot::TYPE_AMELIORATION => $this->sortDreadAmelioration($groupe, $instance, $sort, $acteur),
            Mot::TYPE_DRAIN => $this->sortDreadDrain($groupe, $quete, $instance, $sort, $cibles, $acteur),
            default => $this->sortDreadGenericJournal($groupe, $sort, $acteur),
        };
    }

    // ------------------------------------------------------------------
    // Internals — le calcul des dégâts, commun aux six sorts offensifs
    // ------------------------------------------------------------------

    /**
     * DÉGÂTS D'UN SORT DE DREAD SUR UNE CIBLE — le seul calcul qui fasse foi.
     *
     * Quatre résolutions coexistent, une par carte, et il faut qu'elles vivent
     * au même endroit : la précédente version lançait des dés de combat contre
     * une défense, point, et les six cartes de dégâts en décrivent quatre.
     *
     *  - `des_rouges` : montant FIXE que la cible réduit à coups de d6 BRUTS,
     *    chaque 5-6 annulant 1 point (*Ball of Flame*, *Firestorm*). ⚠ Le seuil
     *    se lit sur le d6 brut, jamais sur une face de combat : les nôtres
     *    fusionnent 4-5 en bouclier blanc et écraseraient la moitié de la règle.
     *    Elle REMPLACE la défense, d'où `defense_applicable: false`.
     *  - `paliers_d6` : un d6, une table de seuils (*Channel Dread*).
     *  - `des_combat_crane` : un dé de combat, seul un crâne fait mal
     *    (*Creeping Grasp*).
     *  - défaut : `des_degats` dés de combat contre la défense du héros, la
     *    résolution historique.
     *
     * ⚠ La **Résistance magique** d'un boss n'a rien à faire ici : elle protège
     * un MONSTRE des sorts d'un héros, jamais un héros des sorts du MJ.
     *
     * @return array{degats: int, detail: array<string, mixed>}
     */
    public function degatsInfliges(
        SortDread $sort,
        Quete $quete,
        ?InstanceMonstre $instance,
        ?Personnage $personnage,
        int $pvCible = 0,
        ?int $desDefenseMonstre = null,
    ): array {
        $resistance = (string) data_get($sort->effet, 'resistance', '');

        if ($resistance === Mot::RESISTANCE_DES_ROUGES) {
            $degats = (int) data_get($sort->effet, 'degats_fixes', 0);
            $nb = (int) data_get($sort->effet, 'des_resistance', 0);
            $des = [];

            for ($i = 0; $i < $nb; $i++) {
                $de = $this->des->d6();
                $des[] = $de;

                if (DeRouge::reussit($de)) {
                    $degats--;
                }
            }

            return ['degats' => max(0, $degats), 'detail' => ['des_rouges' => $des, 'degats_bruts' => (int) data_get($sort->effet, 'degats_fixes', 0)]];
        }

        if ($resistance === Mot::RESISTANCE_PALIERS_D6) {
            $de = $this->des->d6();
            // Un piège n'a pas de monstres adjacents qui le renforcent (`$instance` nul) : bonus nul.
            $bonus = $instance === null ? 0 : $this->bonusLanceursAdjacents($sort, $quete, $instance);
            // AMAS DE CRISTAL (mode classique, lot E2 — Delthrak p. 3) : +1 au lanceur qui touche un cristal debout.
            $cristal = $instance === null ? 0 : $this->bonusCristauxAdjacents($sort, $quete, $instance);
            $total = $de + $bonus + $cristal;

            return [
                'degats' => $this->degatsSelonPaliers($total, (array) data_get($sort->effet, 'paliers', [])),
                'detail' => ['de' => $de, 'lanceurs_adjacents' => $bonus, ...($cristal > 0 ? ['cristal' => $cristal] : []), 'total' => $total],
            ];
        }

        if ($resistance === Mot::RESISTANCE_DES_COMBAT_CRANE) {
            $volee = (new Combat($this->des))->resoudreAttaque(
                desAttaque: 1,
                desDefense: 0,
                typeDefenseur: TypeFigurine::Heros,
                pvBodyDefenseur: $pvCible,
            );

            return [
                'degats' => $volee->touches > 0 ? (int) data_get($sort->effet, 'degats_fixes', 1) : 0,
                'detail' => ['crane' => $volee->touches > 0] + $volee->pourJournal(),
            ];
        }

        // Montant fixe sans jet du tout (*Chill*, *Lightning Bolt*) : pas de
        // `resistance`, pas de dés d'attaque — la carte donne un nombre.
        if (data_get($sort->effet, 'degats_fixes') !== null) {
            return ['degats' => (int) data_get($sort->effet, 'degats_fixes'), 'detail' => ['degats_fixes' => true]];
        }

        // ⚠ La défense n'existe que pour un héros. Un monstre pris dans la
        // zone n'en a pas ici : les trois cartes qui frappent « heroes OR
        // monsters » posent toutes `defense_applicable: false`, et inventer
        // une parade pour la créature reviendrait à écrire une règle que la
        // carte ne porte pas.
        // Exception portée par la carte *Lightning Strike* (Storm Master) : « Anyone
        // hit must defend normally » — héros OU monstre. Le monstre ne pare que si
        // l'appelant lui donne sa défense (`desDefenseMonstre`).
        $defense = (bool) data_get($sort->effet, 'defense_applicable', true)
            ? ($personnage !== null ? $this->sorts->desDefenseHeros($personnage) : (int) $desDefenseMonstre)
            : 0;

        $volee = (new Combat($this->des))->resoudreAttaque(
            desAttaque: (int) data_get($sort->effet, 'des_degats', 2),
            desDefense: $defense,
            typeDefenseur: $personnage !== null ? TypeFigurine::Heros : TypeFigurine::Monstre,
            pvBodyDefenseur: $personnage !== null ? (int) $personnage->pv_body : $pvCible,
        );

        return [
            'degats' => $volee->degats,
            'detail' => ['touches' => $volee->touches, 'boucliers' => $volee->boucliers] + $volee->pourJournal(),
        ];
    }

    /**
     * Dégâts lus dans une table de paliers, sur un d6 (*Channel Dread* :
     * « On 1, 2, or 3 = resists. On 4 or 5 = 1 Body Point. On 6+ = 2 »).
     *
     * La table est ordonnée par seuil croissant et le PREMIER seuil atteint
     * gagne ; au-delà du dernier, c'est le dernier qui s'applique — c'est le
     * « 6+ » de la carte, sans lequel le bonus des lanceurs adjacents
     * n'aurait aucun effet.
     *
     * @param  array<array-key, int|string>  $paliers
     */
    private function degatsSelonPaliers(int $total, array $paliers): int
    {
        $degats = 0;

        foreach ($paliers as $seuil => $valeur) {
            $degats = (int) $valeur;

            if ($total <= (int) $seuil) {
                return $degats;
            }
        }

        return $degats;
    }

    /**
     * « For each monster ADJACENT TO THE CASTER THAT CAN CAST THIS SPELL, add
     * 1 point to the die total » (*Channel Dread*).
     *
     * ⚠ « qui sait lancer CE sort », pas « n'importe quel monstre » : c'est ce
     * qui fait de la carte une récompense pour avoir groupé ses lanceurs, et
     * non un bonus de mêlée. Le répertoire est relu par `repertoireSorts()`,
     * donc un archétype nommé compte comme une liste brute.
     */
    private function bonusLanceursAdjacents(SortDread $sort, Quete $quete, InstanceMonstre $instance): int
    {
        if (! (bool) data_get($sort->effet, 'bonus_lanceurs_adjacents', false) || $instance->position_x === null) {
            return 0;
        }

        return $quete->instancesMonstres()->where('etat', 'actif')->with('monstre')->get()
            ->filter(fn (InstanceMonstre $m) => $m->id !== $instance->id
                && $m->position_x !== null
                && Grille::sontAdjacentes(
                    (int) $m->position_x, (int) $m->position_y,
                    (int) $instance->position_x, (int) $instance->position_y,
                carte: $quete->carte,
            )
                && in_array($sort->nom, $this->repertoireDe($m), true))
            ->count();
    }

    /**
     * AMAS DE CRISTAL (*Jungles of Delthrak* p. 3) : « If a monster casts Channel Dread while adjacent to the crystal cluster,
     * they add 1 to their roll result. » Le même sort que `bonusLanceursAdjacents()` (`bonus_lanceurs_adjacents`, la carte
     * *Channel Dread*), et chaque meuble DEBOUT qui porte `amplifie_canaliser_effroi` au contact du lanceur (son emprise
     * entière, `InstanceMonstre::touche()`) ajoute sa valeur. Quêtes CONSTRUITES seulement (mode classique, lot E2) : le mode
     * RPG ne change pas.
     */
    public function bonusCristauxAdjacents(SortDread $sort, Quete $quete, InstanceMonstre $instance): int
    {
        if (! $quete->estConstruite() || ! (bool) data_get($sort->effet, 'bonus_lanceurs_adjacents', false)
            || $instance->position_x === null) {
            return 0;
        }
        $types = Mobilier::query()->get()->filter(fn (Mobilier $m) => (int) data_get($m->effet, 'amplifie_canaliser_effroi', 0) > 0)->keyBy('id');
        if ($types->isEmpty()) {
            return 0;
        }
        $instance->setRelation('quete', $quete);
        $bonus = 0;
        foreach ((array) ($quete->carte?->grille['mobilier'] ?? []) as $entree) {
            $type = $types[(int) ($entree['mobilier_id'] ?? 0)] ?? null;
            if ($type === null || ! empty($entree['detruit']) || ! isset($entree['x'], $entree['y'])) {
                continue;
            }
            $cases = \App\Partie\Salles::cases(['x' => (int) $entree['x'], 'y' => (int) $entree['y'],
                'l' => max(1, (int) ($entree['l'] ?? 1)), 'h' => max(1, (int) ($entree['h'] ?? 1))]);
            if (collect($cases)->contains(fn (array $c) => $instance->touche($c['x'], $c['y']))) {
                $bonus += (int) data_get($type->effet, 'amplifie_canaliser_effroi');
            }
        }

        return $bonus;
    }

    // ------------------------------------------------------------------
    // Internals — résolution par famille
    // ------------------------------------------------------------------

    /**
     * Sorts de dégâts — cible unique ou zone, la seule différence étant le
     * nombre de victimes que `ciblesDuSort()` rend.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadDegats(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        Collection $enVue,
        array $acteur,
    ): array {
        $victimes = $this->ciblesDuSort($sort, $quete, $instance, $cibles, $enVue);
        $monstres = $this->monstresDuSort($sort, $quete, $instance);

        if ($victimes->isEmpty() && $monstres->isEmpty()) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $typeDegat = data_get($sort->effet, 'type_degat');
        $resultats = [];

        // Le mur magique que la ligne rencontre, relevé AVANT les coups : les
        // héros d'avant le mur sont touchés, puis le sort ET le mur s'annulent.
        $murArrete = data_get($sort->effet, 'zone') === Mot::ZONE_RAYON
            ? $this->meilleurRayonDetail($sort, $quete, $instance, $cibles)['mur']
            : null;

        foreach ($victimes as $cible) {
            $resultats[] = $this->frapperHerosDeSort($quete, $instance, $sort, $cible, $typeDegat);
        }

        $collateraux = [];

        foreach ($monstres as $monstre) {
            // « All victims immediately roll 2 red dice » : la créature prise
            // dans la zone résiste comme un héros, avec les mêmes dés — c'est
            // pour cela que le calcul ne demande pas de personnage.
            // Lightning Strike : « Anyone hit must defend normally » — la créature
            // pare avec SA défense de bloc. Les cartes à `defense_applicable:
            // false` ne lisent pas ce paramètre : rien ne change pour elles.
            $calcul = $this->degatsInfliges(
                $sort, $quete, $instance, null, (int) $monstre->pv_body,
                desDefenseMonstre: (int) $monstre->monstre->defense,
            );

            $collateraux[] = $this->blesserMonstre($monstre, (int) $calcul['degats'], $typeDegat) + [
                'monstre' => $monstre->nomAffiche(),
            ] + $calcul['detail'];
        }

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'resultats' => $resultats,
        ];

        // La zone n'est publiée que si le sort en a une : un sort à cible unique
        // qui annoncerait `cases_affectees: []` laisserait croire à une frappe
        // ratée.
        $cases = $this->casesDeZone($sort, $quete, $instance, $cibles);

        if ($cases !== []) {
            $payload['cases_affectees'] = $cases;
        }

        if ($collateraux !== []) {
            $payload['monstres_touches'] = $collateraux;
        }

        // « If a Lightning Strike or Earthquake meets a magical wall, both
        // spells are cancelled, and the pieces are removed from the board. »
        // Annoncé : un mur qui disparaît sans un mot serait un effet muet.
        if ($murArrete !== null && $quete->carte !== null) {
            $entreeMur = (array) ($quete->carte->grille['mobilier'][$murArrete] ?? []);
            $typeMur = Mobilier::find((int) ($entreeMur['mobilier_id'] ?? 0));
            app(MoteurMobilier::class)->retirerMurMagique($quete->carte, $murArrete);
            $payload['mur_annule'] = [
                'nom' => (string) ($typeMur?->nom ?? 'Mur magique'),
                'x' => (int) ($entreeMur['x'] ?? 0),
                'y' => (int) ($entreeMur['y'] ?? 0),
            ];
        }

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * SORT DE DREAD LANCÉ PAR UN PIÈGE — « the Dread spell Ball of Flame is cast on that hero » (Spirit Queen's Torment,
     * G0053 quête 2, note C, p. 5 ; quête 6, note B, p. 9). Le piège n'est pas un monstre : ni lanceur, ni budget d'usage,
     * ni action. Une seule cible, le fouilleur. L'EFFET est lu au catalogue (`SortDreadSeeder`), jamais recopié dans la ligne
     * du piège : `$nomSort` NOMME le sort, rien d'autre.
     *
     * La frappe passe par `frapperHerosDeSort()`, le point que tout sort de Dread emprunte : une défense, une réaction ou une
     * réduction valent donc pour le piège comme pour un monstre. Le Bâton Ancien n'est pas proposé — aucun lanceur à qui
     * renvoyer le sort.
     *
     * Seuls les sorts à DÉGÂTS ont un lecteur ici. Un autre type LÈVE une exception : une donnée qui ne peut pas être jouée
     * ne doit jamais passer pour une règle appliquée. Le registre (`MotsClesPiege`) et `PiegeCoffreSortDreadTest` le vérifient.
     *
     * @return array<string, mixed>  payload `sort_dread`, de la forme de celui d'un monstre, signé du piège
     */
    public function lancerSortDePiege(Quete $quete, string $nomSort, EtatPersonnageQuete $cible, string $nomPiege, ?string $lanceur = null): array
    {
        $sort = SortDread::query()->where('nom', $nomSort)->first()
            ?? throw new \LogicException("Piège « {$nomPiege} » : le sort de Dread « {$nomSort} » est absent du catalogue.");

        // LOT E4 — un sort de CONTRÔLE à rupture par Mind (le Sommeil du coffre, *Spirit Queen's Torment* p. 7) : une victime par
        // appel, une ligne `resultats[]` de la même forme que celle d'un sort de monstre. La salle entière est la boucle de
        // l'appelant (`CoffresPieges::declencher()`, `sort_cibles`). Tout autre contrôle reste refusé, nommé.
        // LOT E4 SUITE — `lanceur` : la statue de Dread Moon q. 7 D lance Frayeur, pas « le piège » (même ordre, autre nom).
        if ($sort->type === Mot::TYPE_CONTROLE) {
            if (! self::controleRompuParMind($sort)) {
                throw new \LogicException("Piège « {$nomPiege} » : « {$nomSort} » est un sort de contrôle sans rupture par Mind, et aucun piège ne le lance aujourd'hui.");
            }

            return [
                'type' => 'sort_dread',
                'sort' => $sort->nom,
                'condition' => (string) data_get($sort->effet, 'condition_appliquee', 'Étourdi'),
                'lanceur' => ['nom' => $lanceur ?? 'Le piège'],
                'resultats' => [$this->controlerHerosDePiege($sort, $cible, $nomPiege)],
            ];
        }

        if ($sort->type !== Mot::TYPE_DEGATS) {
            throw new \LogicException("Piège « {$nomPiege} » : « {$nomSort} » n'est pas un sort de dégâts, et aucun piège ne le lance aujourd'hui.");
        }

        return [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'lanceur' => ['nom' => 'Le piège'],
            'resultats' => [
                $this->frapperHerosDeSort($quete, null, $sort, $cible, data_get($sort->effet, 'type_degat')),
            ],
        ];
    }

    /**
     * Lot E4 suite — un sort de CONTRÔLE qu'un piège ou une statue pose sur un héros : type contrôle, rupture par Mind (Sommeil,
     * Frayeur). Point de passage unique de ce critère : `lancerSortDePiege()` le lit, la validation du constructeur aussi.
     */
    public static function controleRompuParMind(SortDread $sort): bool
    {
        return $sort->type === Mot::TYPE_CONTROLE && data_get($sort->effet, 'resistance') === Mot::RESISTANCE_RUPTURE_PAR_MIND;
    }

    /**
     * UN HÉROS SOUS UN SORT DE CONTRÔLE LANCÉ PAR UN PIÈGE (lot E4) — l'ordre de `sortDreadControle()` pour une victime, sans
     * lanceur : contresort, garde de la Forge du Nain, condition posée (sans compteur : la sortie est une rupture), rupture
     * tentée sur-le-champ (`tenterRuptureHeros()`). Pas de réflet (le Bâton Ancien n'a aucun lanceur à qui renvoyer le sort),
     * pas de jet à la pose (`RESISTANCE_RUPTURE_PAR_MIND` : le sort prend). ⚠ Copie délibérée de l'ordre, à fusionner si le
     * contrôle d'un héros se généralise : `sortDreadControle()` reste le live des monstres (RPG, arène) et n'est pas touché.
     *
     * @return array<string, mixed>  une ligne de `resultats` : `cible`, `contresort`?, `garde_par_forge`?, `effet_applique`, `condition`, `rupture_immediate`
     */
    private function controlerHerosDePiege(SortDread $sort, EtatPersonnageQuete $cible, string $nomPiege): array
    {
        $personnage = $cible->personnage;
        $condition = (string) data_get($sort->effet, 'condition_appliquee', 'Étourdi');
        $ligne = ['cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom]];

        // `poserConditionHeros()` rend sans rien poser quand la condition manque au catalogue : la ligne dirait « appliqué »
        // à tort. Une donnée qui ne peut pas être jouée ne passe jamais pour une règle appliquée.
        if (! Condition::where('nom', $condition)->exists()) {
            throw new \LogicException("Piège « {$nomPiege} » : la condition « {$condition} » est absente du catalogue, le sort ne peut rien poser.");
        }

        $contresort = $this->tenterContresort($personnage);

        if ($contresort !== null) {
            $ligne['contresort'] = $contresort;

            if ($contresort['reussi']) {
                $ligne['effet_applique'] = false;

                return $ligne;
            }
        }

        if (app(Equipement::class)->ignorerPremierEtatDuCombat($personnage, $cible, $condition)) {
            $ligne['effet_applique'] = false;
            $ligne['garde_par_forge'] = true;

            return $ligne;
        }

        // La source nomme le SORT (`sort_dread:<nom>`), comme pour un monstre : c'est elle que lit le jet de rupture du début de
        // tour (`MoteurSorts::conditionsARompre()`). Avec `piege:<nom>`, un héros endormi par le coffre ne tentait jamais de se
        // réveiller, et la quête restait figée (partie d'essai du lot E4, 2026-11-29).
        $this->poserConditionHeros($personnage, $condition, 0, 'sort_dread:'.$sort->nom);
        $ligne['effet_applique'] = true;
        $ligne['condition'] = $condition;

        $rupture = $this->sorts->tenterRuptureHeros($personnage, $condition);
        $ligne['rupture_immediate'] = $rupture;

        if ($rupture['rompu']) {
            $ligne['effet_applique'] = false;
        }

        return $ligne;
    }

    /**
     * UN HÉROS FRAPPÉ PAR UN SORT DE DREAD — le point de passage unique de la frappe d'un héros, pour le sort d'un MONSTRE
     * (`sortDreadDegats()`) comme pour le sort d'un PIÈGE (`lancerSortDePiege()`). Une seule résolution : défenses (Anneau de
     * Feu, Potion de résistance à la magie), dés rouges (`degatsInfliges()`), interceptions de `MoteurDegats::infligerAHeros()`
     * (réductions, réactions hors tour), réveil, chute. Extrait le 2026-10-29 : la boucle vivait dans `sortDreadDegats()` seule.
     *
     * `$instance` vaut `null` pour un piège, qui n'a pas de lanceur : pas de `lanceur_id` (le Bâton Ancien n'a rien à renvoyer,
     * `MoteurReactions::deposerReflet()` le constate) et pas de bonus de lanceurs adjacents (paliers d6 seulement).
     *
     * @return array<string, mixed>  une entrée de `resultats` : `absorbe`, ou `degats` + `pv_body_apres` + `cible_tombee` + détail
     */
    private function frapperHerosDeSort(
        Quete $quete,
        ?InstanceMonstre $instance,
        SortDread $sort,
        EtatPersonnageQuete $cible,
        ?string $typeDegat,
    ): array {
        $personnage = $cible->personnage;

        // Anneau de Feu : la carte vise « Fire OR CHAOS FIRE spells » — les
        // sorts de Dread comptent donc autant que ceux des héros. Même
        // lecteur des deux côtés, pour qu'un anneau ne protège pas d'un feu
        // sur deux. Il absorbe pour SA victime seulement : une tempête qui
        // balaie la salle ne s'éteint pas parce qu'un héros la pare.
        // Potion of Magic Resistance (Wizards of Morcar) : annule le sort
        // QUELLE QUE SOIT sa nature — vérifiée en second, après l'immunité
        // typée, pour la même raison qu'elle était lue en second côté
        // équipement (un talent/une charge permanente avant une ressource
        // qui se consomme).
        if ($this->sorts->absorbeDegat($personnage, $typeDegat)
            || $this->sorts->annuleProchainSortDegats($personnage)) {
            return [
                'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
                'absorbe' => true,
                'degats' => 0,
            ];
        }

        $calcul = $this->degatsInfliges($sort, $quete, $instance, $personnage, (int) $personnage->pv_body);

        $subis = $this->degats->infligerAHeros(
            $personnage, $calcul['degats'], MoteurDegats::SOURCE_SORT_DREAD,
            // `lanceur_id` et `des_degats` : le *Bâton Ancien* renvoie CE
            // sort-là à CE lanceur-là. Sans les deux, la réaction ne saurait
            // ni qui viser ni avec quelle force. Un piège n'a pas de lanceur :
            // `lanceur_id` est nul, et la réaction n'est simplement pas offerte.
            [
                'sort' => $sort->nom,
                'lanceur_id' => $instance === null ? null : (int) $instance->id,
                'des_degats' => (int) data_get($sort->effet, 'des_degats', $calcul['degats']),
            ],
        );
        // Ce que l'interception a RÉELLEMENT retiré (Brassard de Glace : −1 sur la Tempête de Glace). `dernierModificateurs()`
        // ne garde que le DERNIER appel à `infligerAHeros()` : on le lit tout de suite. Publié, jamais silencieux (2026-11-12).
        $modificateurs = $this->degats->dernierModificateurs();
        $this->sorts->reveillerHeros($personnage);

        if ((int) $personnage->pv_body === 0 && $subis > 0) {
            $cible->update(['tombe' => true]);
        }

        return [
            'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
            'degats' => $subis,
            'pv_body_apres' => (int) $personnage->pv_body,
            'cible_tombee' => (int) $personnage->pv_body === 0 && $subis > 0,
            ...$calcul['detail'],
            ...($modificateurs !== [] ? ['modificateurs' => $modificateurs] : []),
        ];
    }

    /**
     * Un sort de zone blesse aussi les MONSTRES qui s'y tiennent.
     *
     * ⚠ Passe par `MoteurDegats::infligerAMonstre()` depuis le 2026-10-04 (le
     * point de passage UNIQUE de la mort d'un monstre, que CE chemin-ci aurait
     * autrement contourné en silence) — mais PAS par `infligerAHeros()`, qui
     * n'existe que pour les héros (réactions hors tour, réductions de talent :
     * un monstre n'a ni l'un ni l'autre). Le feu marque la créature comme
     * brûlée, exactement comme un sort de héros : le troll cesse de régénérer,
     * quelle que soit la main qui a allumé la flamme.
     *
     * @return array<string, mixed>
     */
    private function blesserMonstre(InstanceMonstre $monstre, int $degats, ?string $typeDegat): array
    {
        if ($typeDegat === TypeDegat::FEU && ! $monstre->brule) {
            $monstre->update(['brule' => true]);
        }

        $resultatMort = $this->degats->infligerAMonstre(
            $monstre, max(0, $degats), MoteurDegats::SOURCE_SORT_DREAD,
        );

        return [
            'degats' => $resultatMort['degats'],
            'pv_body_apres' => $resultatMort['pv_body'],
            'vaincu' => $resultatMort['vaincu'],
            'changement_phase' => $resultatMort['changement_phase'],
            'reaction_monstre' => $resultatMort['reaction'],
            'reddition_monstre' => $resultatMort['reddition'] ? ['or' => $resultatMort['or_gagne']] : null,
        ];
    }

    /**
     * Sorts de contrôle — une cible ou toute une salle.
     *
     * ⚠ La résistance a changé de nature avec les cartes officielles. Trois
     * mots coexistent désormais et ne veulent pas dire la même chose :
     *  - `jet_mind` décide AU LANCER (aucune carte du paquet ne le fait ;
     *    conservé pour toute donnée héritée) ;
     *  - `aucune` ne laisse aucune chance (*Tempest*) ;
     *  - `rupture_6_par_mind` et `rupture_5_6_un_de` laissent le sort PRENDRE,
     *    et c'est sa poursuite qui est contestée, tout de suite puis à chaque
     *    tour de la victime (`MoteurSorts::tenterRuptureHeros()`).
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadControle(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        Collection $enVue,
        array $acteur,
    ): array {
        $conditionNom = (string) data_get($sort->effet, 'condition_appliquee', 'Étourdi');
        $resistance = (string) data_get($sort->effet, 'resistance', MotsClesSort::RESISTANCE_JET_MIND);
        $victimes = $this->ciblesDuSort($sort, $quete, $instance, $cibles, $enVue);

        if ($victimes->isEmpty()) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $resultats = [];

        foreach ($victimes as $cible) {
            $personnage = $cible->personnage;
            $ligne = ['cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom]];

            // *Creeping Grasp* : « They must roll 1 combat die. If they roll a
            // skull, they suffer 1 Body Point AND are restrained. » Le dégât et
            // l'entrave tiennent au même dé — un seul jet, pas deux.
            if ($resistance === Mot::RESISTANCE_DES_COMBAT_CRANE) {
                $calcul = $this->degatsInfliges($sort, $quete, $instance, $personnage, (int) $personnage->pv_body);
                $ligne += $calcul['detail'];

                if ($calcul['degats'] <= 0 && empty($calcul['detail']['crane'])) {
                    $ligne['effet_applique'] = false;
                    $resultats[] = $ligne;

                    continue;
                }

                $subis = $this->degats->infligerAHeros(
                    $personnage, $calcul['degats'], MoteurDegats::SOURCE_SORT_DREAD,
                    ['sort' => $sort->nom, 'lanceur_id' => (int) $instance->id, 'des_degats' => 1],
                );
                $ligne['degats'] = $subis;
                $ligne['pv_body_apres'] = (int) $personnage->pv_body;

                if ((int) $personnage->pv_body === 0 && $subis > 0) {
                    $cible->update(['tombe' => true]);
                }
            }

            // *MIND LOCK* (F9528 p. 10) : « both attacker and defender roll combat dice equal to their Mind
            // Points. For each skull scored by the attacker, the defender is frozen for one turn. If no skulls
            // are scored against the defender, the spell has no effect. » Crânes NETS (décision de René,
            // 2026-10-15 : les boucliers blancs du héros annulent les crânes comme dans un combat normal).
            // Le sort ne se « rompt » pas à un 6 : il se lève aux cartes rendues ou à trois crânes
            // (`VerrouMental`).
            $nets = 0;

            if ($resistance === Mot::RESISTANCE_OPPOSITION_NETTE) {
                $jet = app(\App\Partie\Classique\RelanceEsprit::class)->lancer($personnage, fn () => (new OppositionMind($this->des))->lancer((int) $instance->pv_mind, (int) $personnage->pv_mind, TypeFigurine::Heros),
                    fn ($j) => $j->cranesNets() > 0);
                $nets = $jet->cranesNets();
                $ligne += [
                    'pv_mind_lanceur' => (int) $instance->pv_mind,
                    'pv_mind_cible' => (int) $personnage->pv_mind,
                    ...$jet->pourJournal(),
                    'cranes_nets' => $nets,
                ];

                if ($nets <= 0) {
                    $ligne['effet_applique'] = false;
                    $resultats[] = $ligne;

                    continue;
                }
            }

            // *Werewolf's Curse* (F7539 p. 10) : « The hero rolls a red die. A roll of 6 means the spell has no
            // effect. » Un seul d6 brut, le 6 seul annule — au lancer, comme `jet_mind`, et non une rupture.
            if ($resistance === Mot::RESISTANCE_UN_DE_ROUGE_SIX) {
                $face = $this->des->d6();
                $ligne['de_malediction'] = $face;

                if ($face === 6) {
                    $ligne['effet_applique'] = false;
                    $resultats[] = $ligne;

                    continue;
                }
            }

            // Résistance au LANCER : seul `jet_mind` en accorde une. Les
            // ruptures, elles, laissent passer le sort.
            if ($resistance === MotsClesSort::RESISTANCE_JET_MIND) {
                $mindHeros = $this->sorts->desResistanceMentale($personnage);
                $jet = app(\App\Partie\Classique\RelanceEsprit::class)->lancer($personnage, fn () => (new SortMental($this->des))->resoudre($mindHeros), fn ($j) => $j->effetApplique());

                $ligne += [
                    'mind_cible' => $mindHeros,
                    'issue' => $jet->issue->value,
                    'succes' => $jet->succes,
                    'faces' => array_map(fn ($f) => $f->value, $jet->faces),
                ];

                if (! $jet->effetApplique()) {
                    $ligne['effet_applique'] = false;
                    $resultats[] = $ligne;

                    continue;
                }
            }

            // `annuler_effet_magique` (Contresort du magicien et du warlock,
            // Verbe ancien du druide) : une SECONDE chance, jet de Mind
            // indépendant, qui annule l'effet magique avant qu'il ne soit posé.
            $contresort = $this->tenterContresort($personnage);

            if ($contresort !== null) {
                $ligne['contresort'] = $contresort;

                if ($contresort['reussi']) {
                    $ligne['effet_applique'] = false;
                    $resultats[] = $ligne;

                    continue;
                }
            }

            // Gardée (Forge du Nain, reference/04_market.md) : « Ignore le
            // premier état subi d'un combat (étourdi / apeuré) ». C'est ICI,
            // et nulle part ailleurs, qu'un sort de CONTRÔLE du MJ pose une
            // condition sur un héros — le seul point de passage de
            // `poserConditionHeros()`. La fenêtre se réarme au même instant
            // et par le même prédicat que la récupération des Styles
            // Élémentaires du Moine (`MoteurSorts::rythmerBuffsDeVue()` →
            // `MoteurSorts::monstreEnVue()`) : jamais une seconde
            // implémentation de « un monstre me voit ».
            if (app(Equipement::class)->ignorerPremierEtatDuCombat($personnage, $cible, $conditionNom)) {
                $ligne['effet_applique'] = false;
                $ligne['garde_par_forge'] = true;
                $resultats[] = $ligne;

                continue;
            }

            // *MIND LOCK* : « That hero takes a Mind Lock card for each turn they are affected » —
            // les cartes sont PRÊTÉES d'abord (bornées par la main du Sorcier), et c'est le nombre prêté
            // qui dit combien de tours le héros est gelé. Aucune carte en main : le sort ne prend pas.
            if ($resistance === Mot::RESISTANCE_OPPOSITION_NETTE) {
                $prises = app(VerrouMental::class)->enregistrer($cible, $instance, $sort, $nets);

                if ($prises <= 0) {
                    $ligne['effet_applique'] = false;
                    $resultats[] = $ligne;

                    continue;
                }

                $ligne['tours_geles'] = $prises;
            }

            // Une condition dont la sortie est une RUPTURE ne porte pas de
            // compteur : elle dure jusqu'au 6, point. Les autres prennent la
            // durée déclarée par le sort, sinon celle du catalogue.
            $this->poserConditionHeros(
                $personnage,
                $conditionNom,
                in_array($resistance, Mot::RESISTANCES_RUPTURE, true)
                    ? 0
                    : data_get($sort->effet, 'duree_tours'),
                'sort_dread:'.$sort->nom,
            );

            $ligne['effet_applique'] = true;
            $ligne['condition'] = $conditionNom;

            // « The spell can be broken IMMEDIATELY or on a future turn » : la
            // victime tente sa chance sur-le-champ, avant même de subir un tour
            // sous l'emprise. Sans ce premier jet, les quatre cartes de rupture
            // coûteraient toutes un tour plein, ce qu'aucune ne dit.
            if (in_array($resistance, Mot::RESISTANCES_RUPTURE, true)) {
                $rupture = $this->sorts->tenterRuptureHeros($personnage, $conditionNom);
                $ligne['rupture_immediate'] = $rupture;

                if ($rupture['rompu']) {
                    $ligne['effet_applique'] = false;
                }
            }

            // *Bâton Ancien* : un sort de contrôle ne blesse personne, donc
            // n'atteint jamais `MoteurDegats` — et c'est là que toutes les
            // autres réactions naissent. Celle-ci s'ouvre ICI, comme le *Défi du
            // chevalier* le fait pour un errant qui surgit.
            // ⚠ Pas pour un sort EN OPPOSITION de Mind : le reflet ne sait renvoyer qu'un dégât, une
            // condition mappée (`REFLET_CONDITIONS`) ou un *Commandement* — « Verrou mental » n'est aucun
            // des trois, et le renvoyer en ferait un Commandement que la carte n'a jamais été.
            if ($ligne['effet_applique'] && $resistance !== Mot::RESISTANCE_OPPOSITION_NETTE) {
                $ligne['reflet_propose'] = app(MoteurReactions::class)->proposerRefletControle($personnage, [
                    'sort' => $sort->nom,
                    'lanceur_id' => (int) $instance->id,
                    'condition' => $conditionNom,
                ]);
            }

            $resultats[] = $ligne;
        }

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'condition' => $conditionNom,
            'resultats' => $resultats,
        ];

        $cases = $this->casesDeZone($sort, $quete, $instance, $cibles);

        if ($cases !== []) {
            $payload['cases_affectees'] = $cases;
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Invocation : la composition du renfort est TIRÉE SUR UN d6.
     *
     * ⚠ Notre version invoquait deux squelettes, point — les quatre cartes
     * d'invocation donnent chacune une table (« on 1-2 = 4 skeletons ; on 3-4 =
     * 3 skeletons, 2 zombies ; on 5-6 = 2 zombies, 2 mummies »). C'est la table
     * qui sépare un renfort d'une bascule de combat, et c'est elle qui rend le
     * sort digne d'un palier boss.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadInvocation(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        array $acteur,
        ?Collection $cibles = null,
    ): array {
        // Renfort FIXE (`invoque`, Summon Mummy / Call Skeletons) : aucun dé.
        $fixe = (array) data_get($sort->effet, 'invoque', []);
        $de = $fixe === [] ? $this->des->d6() : null;
        $composition = $this->compositionInvoquee($sort, $de ?? 0);

        $cases = (bool) data_get($sort->effet, 'invoque_en_vue', false)
            ? $this->casesDInvocation($quete, $instance, $cibles ?? collect(), array_sum($composition))
            : null;

        $invoques = $this->invoquerSbires($quete, $instance, $composition, $cases);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'invoques' => $invoques,
        ];

        if ($de !== null) {
            $payload['de'] = $de;
        }

        // *Call Orcs* / *Call Goblins* : « They may move and attack immediately
        // unless they have already done so this turn ». Les créatures qui
        // viennent d'être posées n'ont, par construction, pas encore joué : le
        // résolveur de phase (`phaseMonstres()`) leur donne leur tour TOUT DE
        // SUITE, sur la liste d'ids que ce payload porte.
        if ((bool) data_get($sort->effet, 'activation_immediate', false)) {
            $payload['activation_immediate'] = array_values(array_column($invoques, 'instance_id'));
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * La ligne de `table_d6` que ce jet désigne, sous forme `nom => nombre`.
     *
     * Les seuils sont CROISSANTS et le premier atteint gagne ; un jet au-delà
     * du dernier retombe sur lui — un dé pipé ne doit jamais rendre un renfort
     * vide.
     *
     * @return array<string, int>
     */
    private function compositionInvoquee(SortDread $sort, int $de): array
    {
        // Renfort fixe : « places a mummy », « up to 2 skeletons » — la carte
        // donne un nombre, pas une table.
        $fixe = (array) data_get($sort->effet, 'invoque', []);

        if ($fixe !== []) {
            return array_map('intval', $fixe);
        }

        $table = (array) data_get($sort->effet, 'table_d6', []);
        $composition = [];

        foreach ($table as $ligne) {
            $composition = (array) data_get($ligne, 'invoque', []);

            if ($de <= (int) data_get($ligne, 'jusqu_a', 6)) {
                break;
            }
        }

        // Repli : un sort d'invocation sans table (donnée héritée) invoque les
        // morts-vivants de base, le comportement d'avant les cartes.
        return $composition === [] ? ['Squelette' => self::NB_SBIRES_INVOQUES] : $composition;
    }

    /**
     * *Réanimation* : « reanimate ALL DEFEATED skeletons, zombies, or mummies
     * IN THE SAME ROOM as the spellcaster. These monsters rise from the floor,
     * with all lost Body Points restored, and attack the heroes again. »
     *
     * ⚠ Le seul sort du paquet qui rende une victoire réversible, et il ne
     * demandait rien de neuf : nos instances vaincues restent en base
     * (`etat != actif`) avec leur position. Il n'y avait qu'à les relever.
     *
     * ⚠ Elle consomme le verrou d'invocation, comme les quatre autres : un
     * nécromancien qui relèverait ses morts à chaque tour rendrait toute salle
     * impossible à nettoyer.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadReanimation(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        array $acteur,
    ): array {
        $instance->update(['invocation_dread_utilisee' => true]);

        $releves = [];

        foreach ($this->mortsVivantsARelever($quete, $instance, $sort) as $mort) {
            $mort->update([
                'etat' => 'actif',
                'pv_body' => (int) $mort->pvBodyMax(),
            ]);

            $releves[] = [
                'instance_id' => $mort->id,
                'monstre' => $mort->nomAffiche(),
                'x' => (int) $mort->position_x,
                'y' => (int) $mort->position_y,
            ];
        }

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'releves' => $releves,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * *Rouille* (carte *Rust*) : « causes any one metal sword or helmet to
     * become so thin, brittle, and useless that IT CAN NEVER BE USED AGAIN.
     * Not effective against artifacts. »
     *
     * ⚠ Le seul sort du paquet dont l'effet SURVIT À LA QUÊTE — la pièce quitte
     * l'inventaire pour de bon (arbitrage de René, 2026-09-04 : « c'est correct
     * qu'un joueur puisse perdre un objet »). Il n'y a donc ni condition, ni
     * rupture, ni durée : rien à annuler plus tard.
     *
     * ⚠ Le recalcul des dés passe par `Equipement::recalculerCombat()`, le même
     * point de passage que l'arme lancée : `des_attaque` et `des_defense` sont
     * des COLONNES tenues à jour à l'équipement, pas un calcul à la volée.
     * Supprimer la ligne sans recalculer laisserait le héros frapper avec une
     * épée qu'il n'a plus.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadDestruction(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        Collection $enVue,
        array $acteur,
    ): array {
        // La victime est choisie sur ce qu'il y a À PRENDRE : parmi les héros en
        // vue, celui dont la meilleure pièce rouillable vaut le plus cher. Un
        // ciblage « le plus proche » aurait rongé la dague du voisin en laissant
        // l'armure de plates à trois cases.
        $victime = null;
        $piece = null;

        foreach ($this->ciblesDuSort($sort, $quete, $instance, $cibles, $enVue) as $candidat) {
            $trouvee = $this->cibleDeRouille($sort, $candidat->personnage);

            if ($trouvee !== null
                && ($piece === null || (int) $trouvee->objet?->prix_base > (int) $piece->objet?->prix_base)) {
                $victime = $candidat;
                $piece = $trouvee;
            }
        }

        if ($victime === null || $piece === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        // VENT VOLEUR (*Thieving Wind*) : « The hero loses one piece of equipment
        // chosen AT RANDOM » — la victime est choisie comme pour la Rouille (celle
        // dont la meilleure pièce vaut le plus), mais la pièce, elle, est TIRÉE
        // parmi toutes les siennes, au dé injectable.
        $auHasard = (bool) data_get($sort->effet, 'detruit.au_hasard', false);

        if ($auHasard) {
            $pieces = $this->piecesRouillables($sort, $victime->personnage)->values();
            $piece = $pieces[app(OubliSorts::class)->indiceAleatoire($this->des, $pieces->count())];
        }

        $personnage = $victime->personnage;
        $nomPiece = (string) $piece->objet?->nom;
        $emplacement = (string) $piece->emplacement;

        $piece->delete();
        app(Equipement::class)->recalculerCombat($personnage->refresh());

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'resultats' => [[
                'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
                'objet_detruit' => $nomPiece,
                'arrache' => $auHasard,
                'emplacement' => $emplacement,
                'des_attaque_apres' => (int) $personnage->des_attaque,
                'des_defense_apres' => (int) $personnage->des_defense,
            ]],
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * La pièce que la *Rouille* peut ronger chez ce héros, ou `null`.
     *
     * Trois conditions, toutes DÉCLARÉES dans `effet.detruit` plutôt que câblées
     * ici — c'est ce qui permettra à une seconde carte de destruction de viser
     * autre chose sans toucher au moteur :
     *  - la matière (`metallique`) : le Bâton, la Baguette et l'Arbalète sont de
     *    bois, ils sont donc immunisés sans qu'aucune exception ne soit écrite ;
     *  - les emplacements (mains et casque) : « sword or helmet » ;
     *  - `epargne_artefacts` : « NOT EFFECTIVE AGAINST ARTIFACTS », mot pour mot.
     *
     * ⚠ Elle ne regarde que l'équipement PORTÉ, jamais le sac : Zargon désigne
     * une pièce qu'il voit, et rouiller une épée de rechange au fond d'un havresac
     * ne se lit pas sur le plateau.
     *
     * La plus CHÈRE d'abord — le sort fait mal, autant qu'il le fasse là où ça
     * se sent.
     */
    private function cibleDeRouille(SortDread $sort, ?Personnage $personnage): ?Inventaire
    {
        return $this->piecesRouillables($sort, $personnage)->first();
    }

    /**
     * TOUTES les pièces que ce sort de destruction peut prendre à ce héros, la
     * plus CHÈRE d'abord. `cibleDeRouille()` en garde la première (Rouille) ;
     * le *Vent voleur* (`detruit.au_hasard`) en tire une au dé.
     *
     * @return \Illuminate\Support\Collection<int, Inventaire>
     */
    private function piecesRouillables(SortDread $sort, ?Personnage $personnage): \Illuminate\Support\Collection
    {
        if ($personnage === null) {
            return collect();
        }

        $regle = (array) data_get($sort->effet, 'detruit', []);
        $emplacements = (array) ($regle['emplacements'] ?? []);

        if ($emplacements === []) {
            return collect();
        }

        return $personnage->inventaire()
            ->whereIn('emplacement', $emplacements)
            ->with('objet')
            ->get()
            ->filter(function (Inventaire $ligne) use ($regle) {
                $objet = $ligne->objet;

                if ($objet === null) {
                    return false;
                }

                if (! empty($regle['metallique']) && ! (bool) $objet->metallique) {
                    return false;
                }

                return empty($regle['epargne_artefacts']) || $objet->rarete !== 'unique';
            })
            ->sortByDesc(fn (Inventaire $ligne) => (int) $ligne->objet?->prix_base)
            ->values();
    }

    // ------------------------------------------------------------------
    // Gel de l'Esprit (Mind Freeze — The Frozen Horror, plan glace phase 2)
    // ------------------------------------------------------------------

    /**
     * « The hero rolls 1 combat die per Mind Point they possess before the
     * attack. If at least one white shield is rolled, they have 1 Mind Point
     * remaining. If not, Mind is reduced to zero [...]. »
     *
     * ⚠ Résolution DÉDIÉE, pas une variante de `degatsInfliges()` : il n'y a
     * ni dés d'attaque ni jet de défense, et le nombre de dés lancés est la
     * JAUGE `pv_mind` du héros AVANT le jet — jamais `attribut_mind`
     * (`MoteurDread::cibleMindFreeze()`). L'issue est un montant à FIXER (1
     * Mind restant, ou zéro), pas un nombre de points à retirer : c'est
     * pourquoi le sort calcule d'abord la PERTE (`avant − cible`) avant
     * d'appeler `MoteurDegats::infligerMindAHeros()`, seul producteur de la
     * jauge.
     *
     * ⚠ L'« état de choc » de la carte N'EST PLUS une dette (portée le
     * 2026-10-01, *Against the Ogre Horde* p. 9, confirmée par Hasbro
     * applicable à toute créature) : un héros réduit à 0 Mind n'y tombe plus
     * (René REVIENT sur son arbitrage du 2026-09-06), il entre en CHOC —
     * `Personnage::estEnChoc()`, lu au moment du jet par `ResolveurTour::frapper()`,
     * `MoteurSorts::desDefenseHerosDetail()` et `MenuMoteur::deplacementDuTour()`.
     * Ce lecteur-ci n'a rien de plus à faire que de laisser la jauge
     * redescendre : le plafond de dés n'est pas une affaire de ce sort.
     *
     * ⚠ ORBE CÉLESTE (Sky Orb) : `MoteurSorts::absorbePartielDegatMind()`
     * grignote la PERTE avant qu'elle n'atteigne `infligerMindAHeros()` — un
     * jeton par point, jusqu'à épuisement. Placé APRÈS le calcul de `$perte`
     * (la cible à 1 ou 0 reste celle du jet, l'Orbe ne change pas ce que la
     * carte du boss décide) mais AVANT le producteur, comme `absorbeDegat()`
     * l'est pour la branche Body.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadMind(
        Groupe $groupe,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $enVue,
        array $acteur,
    ): array {
        // *Mind Burst* a SON jet — l'opposition, et l'écart de crânes — : ni le dé de bouclier blanc de
        // *Mind Freeze*, ni sa cible. Même famille (la jauge de Mind), autre règle.
        if (data_get($sort->effet, 'resistance') === Mot::RESISTANCE_OPPOSITION_ECART) {
            return $this->sortDreadMindBurst($groupe, $instance, $sort, $enVue, $acteur);
        }

        $victime = $this->cibleMindFreeze($enVue, $sort->nom);

        if ($victime === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $personnage = $victime->personnage;
        $avant = (int) $personnage->pv_mind;

        // Autant de dés de COMBAT (faces du jeu) que de Mind POSSÉDÉS — jamais
        // des d6 bruts, la carte parle bien de « combat die ».
        $faces = $this->des->desCombat($avant);
        $succes = in_array(FaceDeCombat::BouclierBlanc, $faces, true);

        // « 1 Mind Point remaining » sur succès, « reduced to zero » sinon :
        // deux VALEURS CIBLES, pas un montant de dégât — d'où la soustraction
        // avant l'appel au producteur, qui lui ne connaît que des pertes.
        $cible = $succes ? 1 : 0;
        $perte = max(0, $avant - $cible);

        $apresOrbe = $this->sorts->absorbePartielDegatMind($personnage, $perte);
        $absorbe = $perte - $apresOrbe;

        $subis = $this->degats->infligerMindAHeros(
            $personnage, $apresOrbe, MoteurDegats::SOURCE_SORT_DREAD_MIND,
            ['sort' => $sort->nom, 'lanceur_id' => (int) $instance->id],
        );

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'resultats' => [[
                'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
                'des' => array_map(fn (FaceDeCombat $f) => $f->value, $faces),
                'bouclier_blanc' => $succes,
                'pv_mind_avant' => $avant,
                'pv_mind_apres' => (int) $personnage->pv_mind,
                'degats_mind' => $subis,
                // Orbe Céleste : un effet automatique que rien n'annonce est
                // injouable — le joueur doit voir POURQUOI il a perdu moins que
                // le jet ne le disait.
                'mind_absorbe' => $absorbe,
                // ⚠ `entre_en_choc`, PLUS `cible_tombee` (René, 2026-10-01) :
                // 0 Mind met en état de choc, ça ne fait plus tomber — cette
                // clé est lue par `JournalCombat::sortDread()` au lieu de la
                // branche générique « s'effondre ! ».
                'entre_en_choc' => (int) $personnage->pv_mind === 0 && $subis > 0,
            ]],
        ];
        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * Cible de Gel de l'Esprit : le héros EN VUE dont la JAUGE `pv_mind` est
     * la plus faible, parmi ceux qui en ont encore. ⚠ `pv_mind`, JAMAIS
     * `attribut_mind` — la carte dit « per Mind Point POSSESSED », c'est-à-
     * dire la jauge, et confondre les deux ferait résister moins bien un
     * héros déjà entamé par ses propres soins, une règle que personne n'a
     * écrite. Un héros à 0 Mind est déjà EN CHOC — « a creature cannot go
     * below 0 Mind Points » — le geler ne dirait rien de plus, `null` l'exclut
     * du calcul comme de la cible.
     *
     * ⚠ BRASSARD DE GLACE (2026-11-12) : un porteur IMMUNISÉ à ce sort n'est jamais retenu — ni comme cible, ni comme
     * raison de le lancer (`sortUtilisable()` passe par ici aussi) : un boss qui ne voit que des porteurs ne le lance pas.
     * Le sort vise alors le héros suivant, s'il en reste un.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     */
    private function cibleMindFreeze(Collection $enVue, string $nomSort): ?EtatPersonnageQuete
    {
        return $enVue
            ->filter(fn (EtatPersonnageQuete $e) => (int) $e->personnage->pv_mind > 0)
            ->reject(fn (EtatPersonnageQuete $e) => app(Equipement::class)->immuniseSortNomme($e->personnage, $nomSort))
            ->sortBy(fn (EtatPersonnageQuete $e) => (int) $e->personnage->pv_mind)
            ->first();
    }

    // ------------------------------------------------------------------
    // Les Sorciers du Dread d'Against the Ogre Horde (F9528 p. 10-11) :
    // Mind Burst, et Dominate. (Mind Lock passe par `sortDreadControle()` — sa
    // condition et son gel vivent dans `VerrouMental`.)
    // ------------------------------------------------------------------

    /**
     * *MIND BURST* : « Each time they cast Mind Burst, they discard one of their spell cards. When Mind
     * Burst is cast, both attacker and defender roll combat dice equal to their Mind Points. The
     * combatant with the most rolled skulls (be it attacker or defender) then inflicts Mind Point damage
     * on their opponent. The damage dealt is equal to the difference in skulls rolled by each combatant.
     * If they have an equal amount of skulls, neither takes damage. » (p. 11)
     *
     * Crânes BRUTS des deux côtés, sans boucliers — c'est la lettre du livret, et son exemple (5 dés contre
     * 6, « the wizard rolled two more skulls than their opponent ») la tient. ⚠ Contrairement à *Mind Lock* et
     * *Dominate* (décision de René sur les boucliers, 2026-10-15), RIEN n'a été tranché pour celui-ci : la
     * comparaison se lit comme elle est écrite. C'est une lecture à confirmer, nommée dans
     * `docs/regles/sorts-dread.md`.
     *
     * Le gagnant inflige l'écart en dégâts de MIND À L'AUTRE — « lanceur compris » : le Sorcier qui perd perd
     * du Mind (`MoteurDegats::infligerMindAMonstre()`, le premier producteur de Mind côté monstre), et un Mind à
     * zéro met sa créature en ÉTAT DE CHOC (`InstanceMonstre::estEnChoc()`). La carte est défaussée AVANT le
     * jet (`consommerUsage()`), qu'il gagne ou non.
     *
     * Côté héros : l'Orbe Céleste (`absorbePartielDegatMind()`) grignote la perte comme pour *Mind Freeze*.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadMindBurst(
        Groupe $groupe,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $enVue,
        array $acteur,
    ): array {
        $victime = $this->cibleMindBurst($instance, $enVue);

        if ($victime === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $personnage = $victime->personnage;
        $mindLanceurAvant = (int) $instance->pv_mind;
        $mindCibleAvant = (int) $personnage->pv_mind;

        $jet = app(\App\Partie\Classique\RelanceEsprit::class)->lancer($personnage, fn () => (new OppositionMind($this->des))->lancer($mindLanceurAvant, $mindCibleAvant, TypeFigurine::Heros),
            fn ($j) => $j->ecart() > 0);
        $ecart = $jet->ecart();

        $perteHeros = 0;
        $absorbe = 0;
        $perteLanceur = 0;

        if ($ecart > 0) {
            $apresOrbe = $this->sorts->absorbePartielDegatMind($personnage, $ecart);
            $absorbe = $ecart - $apresOrbe;
            $perteHeros = $this->degats->infligerMindAHeros(
                $personnage, $apresOrbe, MoteurDegats::SOURCE_SORT_DREAD_MIND,
                ['sort' => $sort->nom, 'lanceur_id' => (int) $instance->id],
            );
        } elseif ($ecart < 0) {
            $perteLanceur = $this->degats->infligerMindAMonstre(
                $instance, -$ecart, MoteurDegats::SOURCE_SORT_DREAD_MIND,
                ['sort' => $sort->nom, 'victime' => $personnage->nom],
            );
        }

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'resultats' => [[
                'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
                ...$jet->pourJournal(brut: true),
                'pv_mind_lanceur_avant' => $mindLanceurAvant,
                'pv_mind_cible_avant' => $mindCibleAvant,
                // L'écart SIGNÉ du jet : positif, le Sorcier gagne ; négatif, c'est le héros.
                'ecart_cranes' => $ecart,
                'pv_mind_apres' => (int) $personnage->pv_mind,
                'degats_mind' => $perteHeros,
                'mind_absorbe' => $absorbe,
                'entre_en_choc' => (int) $personnage->pv_mind === 0 && $perteHeros > 0,
                // Le Sorcier est blessé par son propre sort quand il perd le jet — « the Dread Sorcerer takes
                // 2 Mind Points of damage » : un effet automatique qui se dit.
                'degats_mind_lanceur' => $perteLanceur,
                'pv_mind_lanceur_apres' => (int) $instance->pv_mind,
                'lanceur_en_choc' => $perteLanceur > 0 && $instance->fresh()->estEnChoc(),
                'cartes_restantes' => CartesDread::restantes($instance, $sort->nom),
            ]],
        ];
        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * Cible de *Mind Burst* : le héros EN VUE qui a le moins de Mind POSSÉDÉ, parmi ceux qui en ont encore et
     * que le Sorcier ne risque pas de perdre contre. Politique nôtre (aucune carte ne dit qui Zargon vise) :
     * jamais un héros dont le Mind dépasse celui du Sorcier — il y perdrait plus souvent que lui, et le
     * livret fait payer le perdant sur sa propre jauge. Un héros à 0 Mind est déjà en choc (« a creature cannot
     * go below 0 Mind Points ») : le viser ne dirait rien de plus.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     */
    private function cibleMindBurst(InstanceMonstre $instance, Collection $enVue): ?EtatPersonnageQuete
    {
        return $enVue
            ->filter(fn (EtatPersonnageQuete $e) => (int) $e->personnage->pv_mind > 0
                && (int) $e->personnage->pv_mind <= (int) $instance->pv_mind)
            ->sortBy(fn (EtatPersonnageQuete $e) => (int) $e->personnage->pv_mind)
            ->first();
    }

    /**
     * Cible de *Dominate* : parmi les héros EN VUE qui ont au moins UN AUTRE héros debout et non caché à
     * frapper, celui dont le Mind est le plus bas (il a le moins de dés pour résister), à égalité celui qui
     * frappe le plus fort. Un héros seul debout n'a personne contre qui être jeté : aucune cible.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  Collection<int, EtatPersonnageQuete>  $cibles  tous les héros debout non cachés
     */
    private function cibleDomination(Collection $enVue, Collection $cibles): ?EtatPersonnageQuete
    {
        return $enVue
            ->filter(fn (EtatPersonnageQuete $e) => $cibles->contains(
                fn (EtatPersonnageQuete $autre) => (int) $autre->personnage_id !== (int) $e->personnage_id,
            ))
            ->sortBy(fn (EtatPersonnageQuete $e) => [(int) $e->personnage->pv_mind, -1 * (int) $e->personnage->des_attaque, (int) $e->personnage_id])
            ->first();
    }

    /**
     * *DOMINATE* : « both attacker and defender roll combat dice equal to their Mind Points. If the attacker
     * scores at least two skulls, the hero is Dominated. If the attack is unsuccessful, nothing happens. Zargon
     * hands the affected hero a Dominate card and may immediately take that hero's full movement and action.
     * Zargon may move, fight, cast spells, and perform any other action as the Dominated hero (including
     * attacking other heroes). At the end of the Dread Sorcerer's turn, the spell ends. » (p. 10)
     *
     * Crânes NETS (décision de René, 2026-10-15 : les boucliers du héros annulent les crânes comme dans un
     * combat normal), seuil `cranes_requis`. Le héros n'est ni gelé ni marqué : « immediately » — il est JOUÉ
     * sur-le-champ, à la phase du Sorcier, par {@see HerosJoueParLeMj} (la couture qu'utilise aussi
     * *Possession*), et le sort est fini quand cette méthode rend la main. Son PROPRE tour de ce round est déjà
     * joué — la phase des monstres vient après —, il ne le perd pas : le MJ prend une action de plus.
     *
     * La carte est PRÊTÉE le temps du sort (`effet.carte: prete`) et rendue à son terme : la main du Sorcier
     * n'en est donc pas entamée, il lui en faut seulement UNE (`sortsLancables()`).
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadDomination(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        Collection $enVue,
        array $acteur,
    ): array {
        $victime = $this->cibleDomination($enVue, $cibles);

        if ($victime === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $personnage = $victime->personnage;
        $requis = max(1, (int) data_get($sort->effet, 'cranes_requis', 2));

        $jet = app(\App\Partie\Classique\RelanceEsprit::class)->lancer($personnage, fn () => (new OppositionMind($this->des))->lancer((int) $instance->pv_mind, (int) $personnage->pv_mind, TypeFigurine::Heros),
            fn ($j) => $j->cranesNets() >= $requis);
        $nets = $jet->cranesNets();

        $ligne = [
            'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
            'pv_mind_lanceur' => (int) $instance->pv_mind,
            'pv_mind_cible' => (int) $personnage->pv_mind,
            ...$jet->pourJournal(),
            'cranes_nets' => $nets,
            'cranes_requis' => $requis,
            'effet_applique' => false,
        ];

        // ⚠ Reçoit la ligne en ARGUMENT : une fonction fléchée capture `$ligne` PAR VALEUR à sa création, et ne
        // verrait jamais « domine » / « actions_domine » posés plus bas.
        $enveloppe = fn (array $l): array => [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'resultats' => [$l],
        ];

        // « If the attack is unsuccessful, nothing happens. »
        if ($nets < $requis) {
            $recu = $enveloppe($ligne);
            Journal::ajouter($groupe, 'action', $recu, $acteur);

            return $recu;
        }

        // Le Contresort (talent) est une SECONDE chance contre tout effet magique posé sur le héros.
        $contresort = $this->tenterContresort($personnage);

        if ($contresort !== null) {
            $ligne['contresort'] = $contresort;

            if ($contresort['reussi']) {
                $recu = $enveloppe($ligne);
                Journal::ajouter($groupe, 'action', $recu, $acteur);

                return $recu;
            }
        }

        // LE MJ JOUE LE HÉROS — tout de suite, jusqu'à la fin du tour du Sorcier.
        $actions = app(HerosJoueParLeMj::class)->jouer(
            $groupe, $quete, $personnage, $victime->fresh(), ControleMj::domination(),
        );

        $ligne['effet_applique'] = true;
        $ligne['domine'] = true;
        $ligne['actions_domine'] = $actions;
        $ligne['fin_domination'] = true;
        $ligne['cartes_restantes'] = CartesDread::restantes($instance, $sort->nom);

        $recu = $enveloppe($ligne);
        Journal::ajouter($groupe, 'action', $recu, $acteur);

        return $recu;
    }

    // ------------------------------------------------------------------
    // Mur de Glace (Ice Wall — The Frozen Horror, plan glace phase 2)
    // ------------------------------------------------------------------

    /**
     * « Zargon may place up to 4 spaces of solid ice on the board. These
     * spaces block movement, but not line of sight. Each space of ice lasts
     * as long as the spellcaster can see it, or until it has taken a total
     * of 5 skulls from attacks made against it. »
     *
     * Écrit sur `carte.grille['glace']`, une couche DÉDIÉE et NON le
     * catalogue `terrains` — voir le commentaire de `FabriqueGrille::pour()`
     * pour la raison exacte (une entrée du catalogue serait candidate au
     * tirage STATIQUE de `AssembleurCarte::placerTerrains()`, ce qu'une pose
     * de sort ne doit jamais être). Chaque case porte `source_instance_id`
     * (pour l'entretien lié à la vue de CE lanceur) et `cranes: 0` (pour
     * `endommagerMurDeGlace()`).
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadMurDeGlace(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $enVue,
        array $acteur,
    ): array {
        $maxCases = (int) data_get($sort->effet, 'cases_max', 4);
        $retenues = $this->planMurDeGlace($quete, $instance, $enVue, $maxCases);

        if ($retenues === []) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $carte = $quete->carte;
        $grilleData = (array) $carte->grille;
        $existantes = (array) ($grilleData['glace'] ?? []);

        foreach ($retenues as $case) {
            $existantes[] = [
                'x' => $case['x'], 'y' => $case['y'],
                'source_instance_id' => (int) $instance->id,
                'cranes' => 0,
            ];
        }

        $grilleData['glace'] = $existantes;
        $carte->update(['grille' => $grilleData]);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'cases' => $retenues,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Jusqu'à `$maxCases` cases de glace CANDIDATES — POINT DE PASSAGE UNIQUE
     * du choix (`sortUtilisable`) ET de la résolution : deux lectures de la
     * même pose finiraient toujours par diverger (la leçon de la Tempête de
     * feu).
     *
     * ⚠ Aucune règle de placement stratégique n'est donnée par la carte
     * (« Zargon may place... ») : porté au plus simple défendable — les
     * PREMIÈRES cases du chemin RÉEL entre le lanceur et le héros en vue le
     * plus proche, en partant DU LANCEUR. Un rempart qui se dresse contre le
     * lanceur lui-même maximise aussi sa chance de rester dans son propre
     * champ de vision, condition d'entretien de la carte.
     *
     * ⚠ INVARIANT DUR : chaque candidate qui isolerait une case aujourd'hui
     * accessible depuis le lanceur est ÉCARTÉE — jamais imposée. Même
     * raisonnement qu'à la génération de la carte
     * (`AssembleurCarte::terrainCasseraitConnexite()`), porté ici pour une
     * pose EN COURS DE PARTIE en comparant l'ATTEIGNABLE du lanceur
     * avant/après (`Grille::casesAtteignables()`) — pas une seconde boucle de
     * décor : c'est la même `FabriqueGrille::pour()` que joue le groupe.
     *
     * ⚠ LES FIGURES SONT EFFACÉES DE CE CALCUL
     * (`Grille::autoriserFranchissementFigures()`), et c'est une correction,
     * pas une négligence : une case occupée n'est JAMAIS « atteignable »
     * (`estTraversable()`), donc le héros visé — qui se tient précisément sur
     * SA case — ne compterait jamais parmi les cases à protéger, et une glace
     * qui le coupe du reste du donjon ne « casserait » rien aux yeux d'un
     * calcul qui ne l'a jamais vu comme accessible pour commencer. C'est très
     * exactement la lecture STRUCTURELLE de la génération de carte, qui elle
     * non plus ne voit aucune figure (les héros n'existent pas encore à ce
     * moment-là) — la reproduire fidèlement ici, plutôt que d'y ajouter les
     * figures présentes, est ce qui rend l'invariant vrai plutôt que rassurant.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @return list<array{x: int, y: int}>
     */
    private function planMurDeGlace(Quete $quete, InstanceMonstre $instance, Collection $enVue, int $maxCases): array
    {
        if ($enVue->isEmpty() || $instance->position_x === null || $maxCases <= 0) {
            return [];
        }

        $ix = (int) $instance->position_x;
        $iy = (int) $instance->position_y;

        $grilleReelle = FabriqueGrille::pour($quete, exceptInstanceId: $instance->id);
        $cible = $enVue->sortBy(fn (EtatPersonnageQuete $c) => $this->distance($instance, $c))->first();
        $chemin = $this->cheminVersCaseAdjacente($grilleReelle, $ix, $iy, (int) $cible->position_x, (int) $cible->position_y);

        if ($chemin === null || $chemin === []) {
            return []; // déjà au contact, ou hors d'atteinte : rien entre les deux à renforcer
        }

        $existantes = (array) ($quete->carte?->grille['glace'] ?? []);
        $pas = $this->bornePasCarte($quete);

        // ⚠ LES FIGURES NE COMPTENT PAS DANS CE CALCUL — sans quoi le héros
        // visé, occupant sa propre case, ne serait JAMAIS « atteignable »
        // (une case occupée n'est jamais traversable) et une case de glace
        // qui le coupe du reste du donjon ne « casserait » rien aux yeux du
        // test : le héros n'aurait jamais compté comme accessible pour
        // commencer. `autoriserFranchissementFigures()` efface héros et
        // monstres du calcul — seuls les murs, le mobilier, le terrain et la
        // glace déjà posée continuent de border le passage. C'est la lecture
        // STRUCTURELLE, la même que celle de la génération de carte, qui elle
        // non plus ne voit aucune figure (les héros ne sont pas encore
        // placés à ce moment-là).
        $grilleAvant = FabriqueGrille::pour($quete, exceptInstanceId: $instance->id);
        $grilleAvant->autoriserFranchissementFigures();
        $avant = $grilleAvant->casesAtteignables($ix, $iy, $pas);
        $avant["{$ix},{$iy}"] = []; // le lanceur lui-même compte comme toujours atteignable

        $retenues = [];

        foreach (array_slice($chemin, 0, $maxCases * 2) as $case) {
            if (count($retenues) >= $maxCases) {
                break;
            }

            $x = (int) $case['x'];
            $y = (int) $case['y'];

            $dejaGlacee = collect($existantes)->contains(fn (array $c) => (int) $c['x'] === $x && (int) $c['y'] === $y);

            if ($dejaGlacee || $grilleReelle->estOccupeeParFigure($x, $y)) {
                continue; // pas de glace sous une figure, ni deux fois la même case
            }

            $grilleApres = FabriqueGrille::pour($quete, exceptInstanceId: $instance->id);
            $grilleApres->autoriserFranchissementFigures();
            $grilleApres->obstruer([...$retenues, ['x' => $x, 'y' => $y]]);
            $apres = $grilleApres->casesAtteignables($ix, $iy, $pas);
            $apres["{$ix},{$iy}"] = [];

            $isolerait = false;

            foreach (array_keys($avant) as $cle) {
                if ($cle === "{$x},{$y}") {
                    continue; // trivialement bloquée par la case elle-même
                }
                if (! isset($apres[$cle])) {
                    $isolerait = true;

                    break;
                }
            }

            if ($isolerait) {
                continue; // renonce à CETTE case, jamais imposée — invariant dur
            }

            $retenues[] = ['x' => $x, 'y' => $y];
        }

        return $retenues;
    }

    /** Borne haute sûre du nombre de pas d'une BFS sur cette carte (jamais plus de cases que la carte n'en a). */
    private function bornePasCarte(Quete $quete): int
    {
        $cases = (array) ($quete->carte?->grille['cases'] ?? []);
        $hauteur = count($cases);
        $largeur = $hauteur > 0 ? count($cases[0] ?? []) : 0;

        return max(1, $hauteur * $largeur);
    }

    /**
     * Entretien du Mur de Glace : « each space of ice lasts as long as the
     * spellcaster can see it ». Rejoué en tête de `jouerTourDread()`, pour
     * CE lanceur (`source_instance_id`) — les cases qu'il ne voit plus
     * (`ligneDeVue`, figures comprises, même filtre que `ciblesEnVue()`)
     * quittent `carte.grille['glace']`. `null` sans rien à faire, pour que
     * l'appelant n'ajoute aucune ligne au journal.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    private function entretienMurDeGlace(Groupe $groupe, Quete $quete, InstanceMonstre $instance, array $acteur): ?array
    {
        $carte = $quete->carte;

        if ($carte === null || $instance->position_x === null) {
            return null;
        }

        $glace = (array) ($carte->grille['glace'] ?? []);
        $miennes = array_filter($glace, fn (array $c) => (int) ($c['source_instance_id'] ?? 0) === (int) $instance->id);

        if ($miennes === []) {
            return null; // repli rapide : la quasi-totalité des monstres n'a jamais posé de glace
        }

        $grille = FabriqueGrille::pour($quete, exceptInstanceId: $instance->id);
        $ix = (int) $instance->position_x;
        $iy = (int) $instance->position_y;

        $disparues = [];
        $restantes = [];

        foreach ($glace as $cellule) {
            if ((int) ($cellule['source_instance_id'] ?? 0) !== (int) $instance->id
                || $grille->ligneDeVue($ix, $iy, (int) $cellule['x'], (int) $cellule['y'], figuresBloquent: true)) {
                $restantes[] = $cellule;

                continue;
            }

            $disparues[] = ['x' => (int) $cellule['x'], 'y' => (int) $cellule['y']];
        }

        if ($disparues === []) {
            return null;
        }

        $grilleData = (array) $carte->grille;
        $grilleData['glace'] = $restantes;
        $carte->update(['grille' => $grilleData]);

        $payload = [
            'type' => 'glace_dissipee',
            'monstre' => $instance->nomAffiche(),
            'raison' => 'hors_de_vue',
            'cases' => $disparues,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Une case de Mur de Glace encaisse UN dé de combat — « until it has
     * taken a total of 5 skulls from attacks made against it » : seul un
     * CRÂNE compte, exactement comme un coup qui porte. Rend `true` si la
     * case a cédé (et disparaît de `carte.grille['glace']`).
     *
     * ⚠ PUBLIQUE et SANS APPELANT réel à ce jour : « attaquer le mur »
     * demande une option de menu et un chemin de résolution
     * (`MenuMoteur`/`ResolveurTour`), tous deux hors périmètre de cette
     * phase — le compteur de crânes est prêt, câblé et testé directement,
     * exactement comme `MoteurDegats::infligerMindAHeros()` l'a été le temps
     * que *Gel de l'Esprit* existe. DETTE NOMMÉE : le geste du joueur qui
     * appelle cette méthode reste à écrire.
     */
    public function endommagerMurDeGlace(Quete $quete, int $x, int $y, FaceDeCombat $face): bool
    {
        $carte = $quete->carte;

        if ($carte === null || $face !== FaceDeCombat::Crane) {
            return false;
        }

        $seuil = (int) data_get(SortDread::where('nom', 'Mur de Glace')->value('effet'), 'cranes_rupture', 5);
        $glace = (array) ($carte->grille['glace'] ?? []);
        $trouvee = false;
        $detruite = false;
        $restantes = [];

        foreach ($glace as $cellule) {
            if (! $trouvee && (int) $cellule['x'] === $x && (int) $cellule['y'] === $y) {
                $trouvee = true;
                $cranes = (int) ($cellule['cranes'] ?? 0) + 1;

                if ($cranes >= $seuil) {
                    $detruite = true;

                    continue; // ne rejoint pas $restantes : la case a cédé
                }

                $cellule['cranes'] = $cranes;
            }

            $restantes[] = $cellule;
        }

        if (! $trouvee) {
            return false;
        }

        $grilleData = (array) $carte->grille;
        $grilleData['glace'] = $restantes;
        $carte->update(['grille' => $grilleData]);

        if ($detruite && $quete->groupe !== null) {
            Journal::ajouter($quete->groupe, 'action', [
                'type' => 'glace_dissipee',
                'raison' => 'brisee',
                'cases' => [['x' => $x, 'y' => $y]],
            ]);
        }

        return $detruite;
    }

    // ------------------------------------------------------------------
    // Patinage (Skate — The Frozen Horror, plan glace phase 2)
    // ------------------------------------------------------------------

    /**
     * « The spellcaster skates 12 spaces this turn, moving through spaces
     * occupied by heroes and monsters. This effect lasts for one turn. »
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadPatinage(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $enVue,
        array $acteur,
    ): array {
        $portee = (int) data_get($sort->effet, 'cases', 12);
        $plan = $this->planPatinage($quete, $instance, $enVue, $portee);

        if ($plan === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $instance->update(['position_x' => $plan['arrivee']['x'], 'position_y' => $plan['arrivee']['y']]);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'depart' => $plan['depart'],
            'arrivee' => $plan['arrivee'],
            'cases_franchies' => count($plan['franchi']),
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Destination de Patinage — POINT DE PASSAGE UNIQUE du choix ET de la
     * résolution. Cible le héros EN VUE le plus proche par un chemin qui
     * TRAVERSE LES FIGURES (`Grille::autoriserFranchissementFigures()` —
     * distincte d'`autoriserFranchissement()`/Agile, qui lève AUSSI le
     * mobilier : la carte de Patinage ne parle QUE des figures), plafonné à
     * `$portee` cases, en partant du LANCEUR ; l'arrivée recule ensuite
     * jusqu'à la dernière case RÉELLEMENT libre
     * (`derniereCaseFranchissable()`) — même raisonnement que
     * `ResolveurTour::derniereCaseOuSArreter()` : traverser n'est pas
     * s'arrêter.
     *
     * `null` si aucun héros en vue n'offre de chemin, OU si le lanceur est
     * déjà au contact (rien à traverser) — `sortUtilisable()` et la
     * résolution lisent tous deux ce `null`.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @return array{depart: array{x: int, y: int}, arrivee: array{x: int, y: int}, franchi: list<array{x: int, y: int}>}|null
     */
    private function planPatinage(Quete $quete, InstanceMonstre $instance, Collection $enVue, int $portee): ?array
    {
        if ($enVue->isEmpty() || $instance->position_x === null || $portee <= 0) {
            return null;
        }

        $depart = ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y];

        $grille = FabriqueGrille::pour($quete, exceptInstanceId: $instance->id);
        $grille->autoriserFranchissementFigures();

        $meilleur = null;

        foreach ($enVue as $cible) {
            $chemin = $this->cheminVersCaseAdjacente($grille, $depart['x'], $depart['y'], (int) $cible->position_x, (int) $cible->position_y);

            if ($chemin === null || $chemin === []) {
                continue; // hors d'atteinte même en traversant, ou déjà au contact
            }

            if ($meilleur === null || count($chemin) < count($meilleur)) {
                $meilleur = $chemin;
            }
        }

        if ($meilleur === null) {
            return null;
        }

        $franchi = array_slice($meilleur, 0, $portee);
        $arrivee = $this->derniereCaseFranchissable($quete, $instance, $franchi);

        if ($arrivee === null) {
            return null; // aucune case réellement libre sur tout le trajet : pas de progrès
        }

        return ['depart' => $depart, 'arrivee' => $arrivee, 'franchi' => $franchi];
    }

    /**
     * Dernière case du trajet où le patineur a le droit de s'ARRÊTER — même
     * raisonnement que `ResolveurTour::derniereCaseOuSArreter()` (traverser
     * n'est pas s'arrêter) : recul jusqu'à la dernière case RÉELLEMENT libre
     * sur la grille NORMALE (figures comprises). ⚠ Patinage ne traverse ni
     * les murs ni le mobilier (sa carte ne parle QUE des figures) : à la
     * différence de l'éthéré/agile, aucune case du trajet ne peut donc jamais
     * tomber hors d'une salle DÉCOUVERTE — le trajet reste entièrement dans
     * un territoire que le lanceur pouvait déjà, en principe, atteindre à
     * pied. Aucun garde-fou de salle découverte à reprendre ici.
     *
     * @param  list<array{x: int, y: int}>  $chemin
     * @return array{x: int, y: int}|null
     */
    private function derniereCaseFranchissable(Quete $quete, InstanceMonstre $instance, array $chemin): ?array
    {
        $reelle = FabriqueGrille::pour($quete, exceptInstanceId: $instance->id);

        for ($i = count($chemin) - 1; $i >= 0; $i--) {
            $case = $chemin[$i];

            // Mare, Brasier : traversés, jamais une case d'arrivée.
            if ($reelle->estTraversable((int) $case['x'], (int) $case['y'])
                && ! $reelle->arretInterditParTerrain((int) $case['x'], (int) $case['y'])) {
                return $case;
            }
        }

        return null;
    }

    /**
     * *Soothe* / *Restore Dread* : « restores up to N lost Body Points to the
     * spellcaster or any one monster ».
     *
     * ⚠ « up to » : le soin est PLAFONNÉ par ce que la créature a perdu, jamais
     * par ses PV maximum — un monstre à 1 PV sur 3 récupère 2 points, pas 6.
     * C'est le même plafond que les soins des héros.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadSoin(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        array $acteur,
    ): array {
        $cible = $this->cibleSoin($sort, $quete, $instance);

        if ($cible === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $max = (int) $cible->pvBodyMax();
        $rendu = min((int) data_get($sort->effet, 'soin', 0), $max - (int) $cible->pv_body);
        $cible->update(['pv_body' => (int) $cible->pv_body + $rendu]);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'cible' => ['instance_id' => $cible->id, 'nom' => $cible->nomAffiche()],
            'soin' => $rendu,
            'pv_body_apres' => (int) $cible->pv_body,
            'sur_soi' => $cible->id === $instance->id,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Capacité `invocation` (`monstres.capacites`) — même geste que le sort,
     * mais sans usage de Dread. Elle peut nommer ses sbires comme `spawn` le
     * fait (`['invocation' => ['creature' => 'Zombie']]`) ; sans précision, ce
     * sont les morts-vivants de base.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function invocationCapacite(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        array $acteur,
    ): array {
        $creature = data_get($instance->monstre?->capacites, 'invocation.creature');
        $composition = $creature === null
            ? ['Squelette' => self::NB_SBIRES_INVOQUES]
            : [(string) $creature => self::NB_SBIRES_INVOQUES];

        $invoques = $this->invoquerSbires($quete, $instance, $composition);

        $payload = [
            'type' => 'capacite_dread',
            'capacite' => 'invocation',
            'monstre' => $instance->nomAffiche(),
            'invoques' => $invoques,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * **Spawn** (Jungles of Delthrak, p. 48) : « le monstre crée un Spawnling
     * adjacent OU déplace tous ses Spawnlings actifs, **en alternative** à
     * chaque tour ».
     *
     * « En alternative » est la limite écrite, et la seule : pas de plafond de
     * population dans le livret. On n'en invente donc pas — le monstre pond au
     * lieu d'agir, ce qui lui coûte son attaque. Le CHOIX entre les deux options
     * de la carte est le nôtre : il pond quand il n'a personne au contact
     * (attaquer lui est de toute façon interdit), et frappe sinon. Déplacer ses
     * rejetons n'est pas porté — nos monstres se déplacent déjà seuls.
     *
     * La créature engendrée est nommée par la capacité
     * (`['spawn' => ['creature' => 'Rejeton putride']]`) : notre capacité
     * `invocation` ne sait invoquer que ce que dit un SORT, c'est-à-dire des
     * morts-vivants — elle aurait fait cracher des squelettes au serpent.
     *
     * @return array<string, mixed>|null
     */
    public function pondre(Groupe $groupe, Quete $quete, InstanceMonstre $instance, array $acteur): ?array
    {
        $creature = (string) data_get($instance->monstre?->capacites, 'spawn.creature', '');

        if ($creature === '') {
            return null;
        }

        $catalogue = Monstre::where('nom_base', $creature)->first();

        if ($catalogue === null) {
            return null; // catalogue non semé : on n'invente pas de créature
        }

        $grille = $this->grilleQuete($quete, exceptInstanceId: $instance->id);
        $libre = null;

        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
            $x = (int) $instance->position_x + $dx;
            $y = (int) $instance->position_y + $dy;

            if ($grille->estTraversable($x, $y)) {
                $libre = ['x' => $x, 'y' => $y];
                break;
            }
        }

        if ($libre === null) {
            return null; // ceinturé : rien à faire de ce tour
        }

        $rejeton = InstanceMonstre::create([
            'quete_id' => $quete->id,
            'monstre_id' => $catalogue->id,
            'pv_body' => $catalogue->pv_body,
            'pv_mind' => $catalogue->pv_mind,
            'position_x' => $libre['x'],
            'position_y' => $libre['y'],
            'etat' => 'actif',
            'revele' => true,
        ]);

        $this->reinitialiserUsagesInstance($rejeton, $quete);

        $payload = [
            'type' => 'spawn',
            'monstre' => $instance->nomAffiche(),
            'engendre' => ['instance_id' => $rejeton->id, 'nom' => $rejeton->setRelation('monstre', $catalogue)->nomAffiche(),
                'x' => $libre['x'], 'y' => $libre['y']],
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * **Le rejeton s'ACCROCHE** au lieu de frapper (Jungles of Delthrak).
     *
     * Sa fiche officielle porte **Attaque 0** : il ne fait aucun dégât de
     * combat. Sa menace est le JETON — « un jeton posé sur la fiche d'un héros
     * inflige 1 Body Point automatique et indéfendable à chaque fin de tour tant
     * qu'il reste en sa possession, cumulable ». Sur son tour, adjacent à un
     * héros, la figurine devient donc ce jeton et quitte le plateau.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    public function accrocher(Groupe $groupe, InstanceMonstre $instance, Collection $cibles, array $acteur): ?array
    {
        if (! $this->aCapacite($instance, 's_accroche')) {
            return null;
        }

        $porteur = $cibles->first(fn (EtatPersonnageQuete $c) => Grille::sontAdjacentes(
            (int) $c->position_x, (int) $c->position_y,
            (int) $instance->position_x, (int) $instance->position_y,
            carte: $instance->quete?->carte,
        ));

        if ($porteur === null) {
            return null; // personne au contact : il avance, il n'accroche pas
        }

        $porteur->update(['jetons_rejeton' => (int) $porteur->jetons_rejeton + 1]);
        $instance->update(['etat' => 'vaincu']); // la figurine devient le jeton

        $payload = [
            'type' => 'rejeton_accroche',
            'monstre' => $instance->nomAffiche(),
            'cible' => ['personnage_id' => $porteur->personnage_id, 'nom' => $porteur->personnage?->nom],
            'jetons' => (int) $porteur->fresh()->jetons_rejeton,
        ];

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    // ------------------------------------------------------------------
    // Étreinte du Yéti (The Frozen Horror, doc 18 §2)
    // ------------------------------------------------------------------

    /**
     * Établit l'ÉTREINTE sur la victime d'un coup qui vient de porter au
     * moins 1 Body Point (appelé par `ResolveurTour::resoudreAttaqueMonstre()`,
     * le jet qui l'établit reste un jet d'attaque/défense NORMAL — seuls les
     * tours suivants deviennent automatiques).
     *
     * ⚠ Aucun état propre au Yéti : « qui tient qui » se lit entièrement sur
     * la condition posée côté héros, via son `source` (`etreinte:{instance}`)
     * — c'est la même vérité que lit `victimeDeLetreinte()` pour faire taire
     * son attaque, et que libère `libererEtreintesOrphelines()` à sa mort.
     * Deux copies de « qui agrippe qui » auraient fini par diverger — la leçon
     * de `Salles::indexDe()`.
     */
    public function etablirEtreinte(InstanceMonstre $instance, Personnage $personnage): void
    {
        $condition = Condition::where('nom', self::CONDITION_AGRIPPE)->first();

        if ($condition === null) {
            return; // catalogue non semé : on n'invente pas de condition
        }

        $personnage->conditions()->syncWithoutDetaching([
            $condition->id => ['duree' => 0, 'source' => "etreinte:{$instance->id}"],
        ]);
    }

    /**
     * Le héros actuellement agrippé par CETTE instance, ou `null` — dérivé de
     * la condition, jamais d'un état propre au monstre (voir `etablirEtreinte()`).
     * Sert à `ResolveurTour::jouerMonstre()` : « le Yéti ne peut alors faire
     * aucune autre attaque » tant qu'il tient quelqu'un.
     */
    public function victimeDeLetreinte(InstanceMonstre $instance): ?int
    {
        if (! $this->aCapacite($instance, 'etreinte')) {
            return null;
        }

        $condition = Condition::where('nom', self::CONDITION_AGRIPPE)->first();

        if ($condition === null) {
            return null;
        }

        $ligne = DB::table('personnage_conditions')
            ->where('condition_id', $condition->id)
            ->where('source', "etreinte:{$instance->id}")
            ->first();

        return $ligne === null ? null : (int) $ligne->personnage_id;
    }

    /**
     * « …jusqu'à la mort du héros ou celle du Yéti » : si l'agrippeur n'existe
     * plus ou n'est plus `actif`, la prise n'a plus de sens et doit tomber —
     * quel que soit le chemin qui l'a tué (frappe, sort, eau bénite…). Appelé
     * depuis `ResolveurTour::verifierFinDuCombat()`, donc après CHAQUE action
     * de héros : la libération suit la mort du Yéti sans délai, plutôt que
     * d'attendre le prochain tour de la victime.
     *
     * ⚠ `saignerParConditions()` fait la MÊME vérification à son rythme à
     * elle (le tour de la victime) pour éviter un dernier saignement de trop
     * quand le Yéti est déjà mort avant que son tour n'arrive ; celle-ci
     * couvre le cas où c'est un AUTRE héros qui l'a achevé pendant que la
     * victime reste bloquée jusqu'à sa propre prochaine action.
     */
    public function libererEtreintesOrphelines(Quete $quete): void
    {
        $condition = Condition::where('nom', self::CONDITION_AGRIPPE)->first();

        if ($condition === null) {
            return;
        }

        $lignes = DB::table('personnage_conditions')
            ->where('condition_id', $condition->id)
            ->where('source', 'like', 'etreinte:%')
            ->get();

        foreach ($lignes as $ligne) {
            $instanceId = (int) str_replace('etreinte:', '', (string) $ligne->source);

            $vivant = $instanceId > 0 && InstanceMonstre::where('id', $instanceId)
                ->where('quete_id', $quete->id)
                ->where('etat', 'actif')
                ->exists();

            if (! $vivant) {
                DB::table('personnage_conditions')->where('id', $ligne->id)->delete();
            }
        }
    }

    // ------------------------------------------------------------------
    // Vol du Gremlin des glaces (The Frozen Horror, doc 18 §2)
    // ------------------------------------------------------------------

    /**
     * **Le Gremlin des glaces VOLE** un objet non équipé au lieu d'attaquer :
     * « on the GM's turn, attacks OR steals an object (never an EQUIPPED
     * weapon/armour/shield) then flees at full speed ; the object is lost if
     * no hero sees it at the start of the GM's next turn ».
     *
     * Deux temps, un par activation :
     *  1. Au contact d'un héros porteur d'un objet volable et sans butin en
     *     cours, il le prend et fuit à la case libre la plus éloignée des
     *     héros — même lecture que `sortDreadFuite()`/`caseLaPlusEloignee()` :
     *     nos donjons procéduraux n'ont pas de repaire secret marqué à
     *     rejoindre.
     *  2. Tant qu'il porte un butin, chacune de SES activations suivantes ne
     *     fait plus que contrôler la ligne de vue — « au début du tour
     *     suivant du MJ » est ici sa prochaine activation, la seule
     *     granularité que la boucle de round lui donne. Non vu : l'objet est
     *     PERDU pour de bon. Vu : le butin reste, et le tour se joue
     *     normalement ensuite (il peut approcher et attaquer).
     *
     * ⚠ « jamais l'arme/armure/bouclier équipés » exclut `Equipement::SLOTS` :
     * seul ce qui dort au sac ou en consommable est volable.
     * ⚠ La pièce est DÉPLACÉE dans `habillage.vol_objet` (jamais recréée), pour
     * ne perdre ni ses `charges` ni ses `ameliorations` de Forge à la
     * récupération — même précaution que `DonObjet`. `habillage` ride déjà le
     * snapshot (`Sauvegarde::debutQuete()`/`restaurerMonstres()`), donc une
     * reprise ne fait pas disparaître le butin d'un joueur.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    public function voler(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles, array $acteur): ?array
    {
        if (! $this->aCapacite($instance, 'vol_objet')) {
            return null;
        }

        $nomMonstre = $instance->nomAffiche();
        $enCours = (array) data_get($instance->habillage, 'vol_objet');

        // Déjà porteur d'un butin : « un objet », singulier — pas de second
        // vol tant que le premier n'est ni rendu ni perdu. On ne fait que
        // contrôler la vue.
        if ($enCours !== []) {
            if ($this->ciblesEnVue($quete, $instance, $cibles)->isNotEmpty()) {
                return null; // encore vu : le butin reste, tour normal ensuite
            }

            $habillage = $instance->habillage ?? [];
            unset($habillage['vol_objet']);
            $instance->update(['habillage' => $habillage]);

            $perdu = [
                'type' => 'objet_perdu',
                'monstre' => $nomMonstre,
                'objet' => $enCours['objet_nom'] ?? null,
                'cible' => [
                    'personnage_id' => $enCours['personnage_id'] ?? null,
                    'nom' => Personnage::find((int) ($enCours['personnage_id'] ?? 0))?->nom,
                ],
            ];

            // MODE CLASSIQUE (lot E4, *Frozen Horror* p. 4 et q. 10 K) : une quête qui a un repaire des voleurs rattrape l'objet au
            // lieu de le perdre — un objet clé sur SA case, le reste dans la salle du repaire (`Classique\RepaireDesVoleurs`).
            $repaire = app(\App\Partie\Classique\RepaireDesVoleurs::class)->entreposer($quete, $enCours);
            if ($repaire !== null) {
                $perdu['repaire'] = $repaire;
            }
            Journal::ajouter($groupe, 'action', $perdu, $acteur);

            // ce n'est pas une action (le tour se joue normalement ensuite), donc rien
            // ne la RETOURNE : le tampon générique la porte dans le résultat — sans
            // lui, l'objet disparaissait pour toujours sans une ligne au fil.
            app(TamponAnnonces::class)->ajouter($perdu);

            return null;
        }

        $porteur = $cibles->first(fn (EtatPersonnageQuete $c) => Grille::sontAdjacentes(
            (int) $c->position_x, (int) $c->position_y,
            (int) $instance->position_x, (int) $instance->position_y,
        carte: $quete->carte,
    ));

        if ($porteur === null || $porteur->personnage === null) {
            return null; // personne au contact : tour normal (il attaquera)
        }

        $ligne = $porteur->personnage->inventaire()
            ->whereNotIn('emplacement', Equipement::SLOTS)
            ->with('objet')
            ->inRandomOrder()
            ->first();

        if ($ligne === null) {
            return null; // rien à voler au sac : tour normal
        }

        $vol = [
            'personnage_id' => (int) $porteur->personnage_id,
            'objet_id' => $ligne->objet_id,
            'objet_nom' => $ligne->objet?->nom,
            'emplacement' => $ligne->emplacement,
            'quantite' => (int) $ligne->quantite,
            'charges' => $ligne->charges,
            'ameliorations' => $ligne->ameliorations,
        ];

        $ligne->delete();

        $habillage = $instance->habillage ?? [];
        $habillage['vol_objet'] = $vol;
        $instance->update(['habillage' => $habillage]);

        $depart = ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y];
        $caseCible = $this->caseLaPlusEloignee($quete, $instance, $cibles);

        if ($caseCible !== null) {
            $instance->update(['position_x' => $caseCible['x'], 'position_y' => $caseCible['y']]);
        }

        $payload = [
            'type' => 'vol_objet',
            'monstre' => $nomMonstre,
            'cible' => ['personnage_id' => $porteur->personnage_id, 'nom' => $porteur->personnage->nom],
            'objet' => $vol['objet_nom'],
            'depart' => $depart,
            'fuite_vers' => $caseCible ?? $depart,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Récupérable en tuant le Gremlin AVANT qu'il ne sorte de vue : un Gremlin
     * `vaincu` qui porte encore un butin le RESTITUE intact à son propriétaire
     * — même point de passage que `libererEtreintesOrphelines()` juste
     * au-dessus, et pour la même raison : quel que soit le chemin qui l'a tué,
     * la récupération suit sans délai. Appelée depuis
     * `ResolveurTour::verifierFinDuCombat()`.
     *
     * ⚠ Ligne RECRÉÉE (jamais déplacée, contrairement à `DonObjet`) : le vol
     * l'avait déjà SUPPRIMÉE (voir `voler()`), il n'y a donc plus de ligne à
     * déplacer — mais ses `charges`/`ameliorations` d'origine sont conservées
     * telles quelles, ce qui revient au même pour le joueur.
     */
    public function restituerButinsRecuperes(Quete $quete): void
    {
        foreach ($quete->instancesMonstres()->where('etat', 'vaincu')->get() as $instance) {
            $vol = (array) data_get($instance->habillage, 'vol_objet');

            if ($vol === []) {
                continue;
            }

            $personnage = Personnage::find($vol['personnage_id'] ?? null);

            if ($personnage !== null) {
                Inventaire::create([
                    'personnage_id' => $personnage->id,
                    'objet_id' => $vol['objet_id'],
                    'emplacement' => $vol['emplacement'],
                    'quantite' => $vol['quantite'],
                    'charges' => $vol['charges'],
                    'ameliorations' => $vol['ameliorations'],
                ]);
            }

            $habillage = $instance->habillage ?? [];
            unset($habillage['vol_objet']);
            $instance->update(['habillage' => $habillage]);
        }
    }

    /**
     * **Tacticien** — la cible est-elle FLANQUÉE, c'est-à-dire au contact d'un
     * second monstre actif ?
     *
     * L'assaillant lui-même ne compte pas : sans cette exclusion, tout monstre
     * serait son propre flanc et le bonus vaudrait tout le temps.
     */
    public function cibleFlanquee(Quete $quete, InstanceMonstre $assaillant, EtatPersonnageQuete $cible): bool
    {
        // MODE CLASSIQUE (lot E2, 2026-11-27) : « a hero adjacent OR DIAGONAL to another monster » (*Jungles of Delthrak*
        // p. 48, Clever Tactician) — le texte nomme la diagonale (`Grille::sontAdjacentes()`, `$diagonales`). Le mode RPG
        // garde le contact orthogonal.
        $diagonales = $quete->estConstruite();

        return $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true)
            ->whereKeyNot($assaillant->id)
            ->get()
            ->contains(fn (InstanceMonstre $autre) => Grille::sontAdjacentes(
                (int) $autre->position_x, (int) $autre->position_y,
                (int) $cible->position_x, (int) $cible->position_y,
                $diagonales,
            carte: $quete->carte,
        ));
    }

    /**
     * **Venimeux** — « dégât = paralysie, jet de 1 dé rouge pour résister sur
     * 5-6, sinon jeton venin jusqu'à la fin du tour suivant ».
     *
     * Le seuil est lu sur le d6 BRUT (5 ou 6) et non sur une face de combat :
     * nos faces regroupent 4-5 en bouclier blanc, ce qui écraserait la moitié
     * de la règle. Rend `true` si le venin a pris.
     */
    public function appliquerVenin(InstanceMonstre $instance, Personnage $personnage): bool
    {
        if (! $this->aCapacite($instance, 'venimeux')) {
            return false;
        }

        if ($this->des->d6() >= 5) {
            return false; // résisté au jet
        }

        // …et la résistance NOMMÉE d'un talent s'applique aussi : le venin
        // posait sa condition en direct, court-circuitant `Competence::resisteA`
        // par lequel passent tous les autres chemins (pièges, sorts de Dread).
        // Un talent de résistance ne doit pas dépendre de QUI applique l'effet
        // (audit des talents, 2026-08-10).
        if (Competence::resisteA($personnage, self::CONDITION_ENVENIME)) {
            return false;
        }

        $condition = Condition::where('nom', self::CONDITION_ENVENIME)->first();

        if ($condition === null) {
            return false; // catalogue non semé : on n'invente pas de condition
        }

        $personnage->conditions()->syncWithoutDetaching([
            $condition->id => [
                'duree' => $this->dureeAPoserSurHeros(max(1, (int) $condition->duree_defaut), $personnage),
                'source' => self::SOURCE_VENIN,
            ],
        ]);

        return true;
    }

    /**
     * La durée à ÉCRIRE sur une condition à COMPTEUR qu'une créature pose sur un héros.
     *
     * « The effect ends at the end of their next turn » (*Jungles of Delthrak*, F9907 p. 48,
     * « Venomous ») : le venin couvre le prochain tour de la VICTIME. Or `decrementerDurees()`
     * tourne en fin de round, APRÈS les tours de tous les héros et la phase des monstres. Le
     * compteur d'une condition est en TOURS DE LA VICTIME, et le tic de fin de round n'en est un
     * que si la victime a déjà joué CE round-là :
     *
     *  - la victime a encore son tour à jouer ce round (un voisin frappé pendant le tour d'un
     *    autre : Défi du chevalier, errant qui surgit) → son prochain tour est CELUI-CI, le tic de
     *    fin de round viendra après lui : `$tours` tel quel ;
     *  - sinon — phase des monstres (personne n'a plus de tour), victime déjà passée, ou
     *    victime EN PLEIN tour (le tour en cours n'est pas le « prochain ») → son prochain tour
     *    est celui du round suivant, et le tic qui clôt ce round-ci ne compte pas : `$tours + 1`.
     *    Posée à `$tours` seulement, la condition tombait dans la résolution même du coup
     *    (« Envenimé prend fin » aussitôt) et ne paralysait jamais personne.
     *
     * « A encore son tour » est lu par {@see OrdreDuTour} (les créneaux `a_joue`, l'acteur
     * actif) : la règle n'a PAS de seconde copie ici.
     *
     * `0` reste `0` : « pas de compteur », l'expiration vient d'un déclencheur
     * (cf. `docs/regles/vocabulaires-effets.md`).
     *
     * ⚠ Seul le VENIN passe par ici aujourd'hui, et c'est volontaire : c'est la seule condition
     * à compteur qu'une créature pose (les sorts de Dread de contrôle sont tous à rupture ou à
     * déclencheur, `duree_defaut: 0`). `poserConditionHeros()` ne l'appelle pas — rien ne lui
     * fournit encore de compteur : le jour où un sort de Dread posera « N tours » sur un héros,
     * il devra passer par ici, sans quoi il durera N − 1 tours. Une condition posée par un PIÈGE
     * ou un sort AMI pendant le tour de la victime (poison) garde le décompte simple : son
     * premier tic est bien le premier tour qui compte.
     */
    public function dureeAPoserSurHeros(int $tours, Personnage $victime): int
    {
        if ($tours <= 0) {
            return 0;
        }

        return $this->aEncoreSonTourCeRound($victime) ? $tours : $tours + 1;
    }

    /**
     * La victime jouera-t-elle ENCORE ce round — hors le tour qu'elle est peut-être en train de
     * jouer ? Debout, `a_joue` faux, et pas l'acteur actif (`OrdreDuTour`). Faux en phase des
     * monstres (tous ont joué, aucun acteur) et hors quête.
     */
    private function aEncoreSonTourCeRound(Personnage $victime): bool
    {
        $groupe = $victime->groupeActif;
        $etats = $groupe?->queteCourante?->etatsPersonnages()->get();
        $etat = $etats?->firstWhere('personnage_id', $victime->id);

        if ($etat === null || $etat->tombe || $etat->a_joue) {
            return false;
        }

        return ! app(OrdreDuTour::class)->estSonTour($groupe, (int) $victime->id, $etats);
    }

    /**
     * Le pendant de {@see self::dureeAPoserSurHeros()} : la FIN, à la fin du tour du
     * héros que la condition couvrait.
     *
     * « The effect ends at the end of their next turn » : le venin n'a plus d'effet dès que
     * la victime a fini ce tour-là. Or le compteur ne se décompte qu'en fin de ROUND
     * (`decrementerDurees()`), après les tours de tous les héros ET la phase des monstres — le
     * venin restait donc AFFICHÉ sur un héros dont le tour couvert était passé, pendant que
     * ses compagnons jouaient puis que les monstres agissaient (et la fin n'était dite qu'après).
     *
     * Une ligne ne tombe qu'au dernier tour qu'elle compte : `duree` vaut alors 1 — soit le tic
     * de fin de round qu'on avait ajouté à la pose, soit le tour à venir d'une victime qui n'avait
     * pas encore joué (voir `dureeAPoserSurHeros()`, qui décide de l'un ou de l'autre). Un venin
     * posé pendant le PROPRE tour du héros (`duree` 2) n'a pas encore couvert le prochain : il reste.
     *
     * Le décompte de fin de round demeure le filet : un tour clos autrement qu'à la demande du
     * joueur (piège, sommeil, commandement) laisse la ligne jusque-là, et elle tombe alors.
     */
    public function expirerALaFinDuTourDeLaVictime(Personnage $personnage): void
    {
        $lignes = DB::table('personnage_conditions')
            ->where('personnage_id', $personnage->id)
            ->where('source', self::SOURCE_VENIN)
            ->where('duree', 1)
            ->get(['id', 'condition_id']);

        if ($lignes->isEmpty()) {
            return;
        }

        DB::table('personnage_conditions')->whereIn('id', $lignes->pluck('id'))->delete();

        $noms = Condition::query()->whereIn('id', $lignes->pluck('condition_id'))->pluck('nom', 'id');

        foreach ($lignes as $ligne) {
            $this->sorts->annoncerFinCondition(
                $personnage, (string) ($noms[$ligne->condition_id] ?? self::CONDITION_ENVENIME), null,
                'prend fin : la durée est écoulée',
            );
        }
    }

    /**
     * Une condition qu'un COUP de monstre vient de poser sur un héros, décrite pour
     * le payload de ce coup (`conditions_posees`).
     *
     * Le venin et l'étreinte posaient leur condition sans un mot : l'attaque
     * publiait `venin: true` (que rien ne lisait) et `etreinte_etablie` (idem), et
     * seule la FIN de « Envenimé » était dite — un héros se découvrait paralysé sans
     * que le fil ait annoncé pourquoi (partie du 2026-10-10). Le fil rend ce que le
     * serveur a décidé : le nom du catalogue et SA description, jamais une phrase
     * recomposée côté lecteur.
     *
     * ⚠ À appeler pour TOUTE condition qu'un coup de monstre pose, à côté de
     * l'endroit où elle est posée — c'est ce qui la fait dire.
     *
     * @return array{nom: string, description: string|null}
     */
    public function conditionPosee(string $nomCondition): array
    {
        return [
            'nom' => $nomCondition,
            'description' => Condition::where('nom', $nomCondition)->value('description'),
        ];
    }

    /**
     * Où surgissent les créatures d'un sort qui les place « anywhere within
     * sight of the Spellcaster » (*Call Skeletons*) : cases libres que le
     * lanceur VOIT, les plus proches des héros d'abord — un renfort s'appelle
     * là où il gêne. Même opacité que les sorts (`ligneDeVue`, figures
     * bloquantes), même grille que tout le moteur.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return list<array{x: int, y: int}>
     */
    private function casesDInvocation(Quete $quete, InstanceMonstre $instance, Collection $cibles, int $combien): array
    {
        $grille = $this->grilleQuete($quete, exceptInstanceId: $instance->id);
        $lx = (int) $instance->position_x;
        $ly = (int) $instance->position_y;
        // Toute l'emprise du lanceur, pas sa seule ancre (même garde que `casesLibresAdjacentes()`).
        $siennes = $this->casesDuLanceur($grille, $instance);
        $candidates = [];

        for ($y = $ly - 10; $y <= $ly + 10; $y++) {
            for ($x = $lx - 10; $x <= $lx + 10; $x++) {
                if (isset($siennes["{$x},{$y}"]) || ! $grille->estTraversable($x, $y)
                    || ! $grille->ligneDeVue($lx, $ly, $x, $y, figuresBloquent: true)) {
                    continue;
                }

                $proche = $cibles->isEmpty() ? 0 : $cibles->map(
                    fn (EtatPersonnageQuete $c) => abs($x - (int) $c->position_x) + abs($y - (int) $c->position_y),
                )->min();

                $candidates[] = ['x' => $x, 'y' => $y, 'k' => [$proche, abs($x - $lx) + abs($y - $ly)]];
            }
        }

        usort($candidates, fn (array $a, array $b) => $a['k'] <=> $b['k']);

        return array_map(
            fn (array $c) => ['x' => $c['x'], 'y' => $c['y']],
            array_slice($candidates, 0, max(0, $combien)),
        );
    }

    // ------------------------------------------------------------------
    // Wizards of Morcar — les Sorciers du Dread (2026-10-08)
    // ------------------------------------------------------------------

    /**
     * LES DEUX CASES d'un mur magique (*Wall of Ice*, *Wall of Flame*) : « a
     * magical wall […] which covers two squares unoccupied by figures » (Flame
     * ajoute « within the Spellcaster's line of sight », lu via `ligne_de_vue`).
     *
     * Le Sorcier dresse le mur entre lui et le héros EN VUE le plus proche : la
     * première case du chemin qui les sépare, flanquée perpendiculairement
     * (un mur en travers), ou, faute de place, prolongée le long du chemin (un
     * couloir se scelle ainsi). Rend `null` quand rien n'est légal — héros déjà
     * au contact, cases occupées, hors de vue : `sortUtilisable()` ne retient
     * alors pas le sort, comme pour le Mur de Glace.
     *
     * ⚠ AUCUN contrôle de connexité, comme pour le mur du joueur : le mur est
     * attaquable (1 PV, 6 dés de défense) et le menu offre toujours « l'attaquer ».
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @return array{cases: list<array{x: int, y: int}>}|null
     */
    private function planMurMagique(SortDread $sort, Quete $quete, InstanceMonstre $instance, Collection $enVue): ?array
    {
        $cible = $enVue
            ->sortBy(fn (EtatPersonnageQuete $e) => [$this->distance($instance, $e), (int) $e->personnage->pv_body])
            ->first();

        if ($cible === null || $quete->carte === null) {
            return null;
        }

        $grille = $this->grilleQuete($quete, exceptInstanceId: $instance->id);
        $lx = (int) $instance->position_x;
        $ly = (int) $instance->position_y;
        $chemin = $this->cheminVersCaseAdjacente($grille, $lx, $ly, (int) $cible->position_x, (int) $cible->position_y);

        if ($chemin === null || $chemin === []) {
            return null;
        }

        $enVueExigee = (bool) data_get($sort->effet, 'ligne_de_vue', false);
        $legale = fn (int $x, int $y): bool => $grille->estTraversable($x, $y)
            && (! $enVueExigee || $grille->ligneDeVue($lx, $ly, $x, $y, figuresBloquent: true));

        $c = $chemin[0];
        $dx = $c['x'] - $lx;
        $dy = $c['y'] - $ly;
        $perp = $dx !== 0 ? [[0, 1], [0, -1]] : [[1, 0], [-1, 0]];

        if (! $legale($c['x'], $c['y'])) {
            return null;
        }

        $voisines = [];

        foreach ($perp as [$px, $py]) {
            $voisines[] = ['x' => $c['x'] + $px, 'y' => $c['y'] + $py];
        }

        if (isset($chemin[1])) {
            $voisines[] = $chemin[1];
        }

        $voisines[] = ['x' => $c['x'] + $dx, 'y' => $c['y'] + $dy];

        foreach ($voisines as $v) {
            if ($legale($v['x'], $v['y'])
                && Grille::sontAdjacentes((int) $v['x'], (int) $v['y'], (int) $c['x'], (int) $c['y'], carte: $quete->carte)
                && ! ($v['x'] === $lx && $v['y'] === $ly)) {
                return ['cases' => [['x' => $c['x'], 'y' => $c['y']], ['x' => $v['x'], 'y' => $v['y']]]];
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadMurMagique(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $enVue,
        array $acteur,
    ): array {
        $plan = $this->planMurMagique($sort, $quete, $instance, $enVue);
        $nomMur = (string) data_get($sort->effet, 'pose_mur_magique', '');

        if ($plan === null || $quete->carte === null || $nomMur === '') {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        // Le point de passage UNIQUE, celui du Mur de Pierre des héros.
        $mur = app(MoteurMobilier::class)->poserMurMagique($quete->carte, $plan['cases'], $nomMur);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'mur_magique' => true,
            'cases' => $plan['cases'],
            'mobilier' => $mur,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * OURAGAN (*Hurricane*) : le héros EN VUE, aligné orthogonalement avec le
     * lanceur (« in a straight line in front of them »), est repoussé À
     * L'OPPOSÉ « until they hit a wall, another figure, fall down a pit trap or
     * trigger another trap ».
     *
     * Le chemin s'arrête avant tout obstacle de la grille (mur, mobilier, figure
     * — le mur magique compris) ; les pièges, eux, ne l'arrêtent pas ici :
     * `MoteurPieges::repousserFigure()` les déclenche. Rend `null` si aucun héros
     * ne BOUGERAIT (déjà adossé à l'obstacle) : l'ouragan ne se lance pas dans
     * le vide.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @return array{etat: EtatPersonnageQuete, chemin: list<array{x: int, y: int}>}|null
     */
    private function planRepoussement(Quete $quete, InstanceMonstre $instance, Collection $enVue): ?array
    {
        $lx = (int) $instance->position_x;
        $ly = (int) $instance->position_y;
        $meilleur = null;

        foreach ($enVue->sortBy(fn (EtatPersonnageQuete $e) => $this->distance($instance, $e)) as $etat) {
            $hx = (int) $etat->position_x;
            $hy = (int) $etat->position_y;

            if (($hx !== $lx && $hy !== $ly) || ($hx === $lx && $hy === $ly)) {
                continue; // pas aligné « in a straight line »
            }

            $sx = $hx <=> $lx;
            $sy = $hy <=> $ly;
            $grille = FabriqueGrille::pour($quete, exceptPersonnageId: (int) $etat->personnage_id);
            $chemin = [];
            $x = $hx;
            $y = $hy;

            while (count($chemin) < 60 && $grille->estTraversable($x + $sx, $y + $sy)) {
                $x += $sx;
                $y += $sy;
                $chemin[] = ['x' => $x, 'y' => $y];
            }

            if ($chemin !== [] && $meilleur === null) {
                $meilleur = ['etat' => $etat, 'chemin' => $chemin];
            }
        }

        return $meilleur;
    }

    /**
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadRepoussement(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $enVue,
        array $acteur,
    ): array {
        $plan = $this->planRepoussement($quete, $instance, $enVue);

        if ($plan === null || $quete->carte === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        /** @var EtatPersonnageQuete $etat */
        $etat = $plan['etat'];
        $personnage = $etat->personnage;
        $depart = ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];

        $resultat = app(MoteurPieges::class)->repousserFigure($groupe, $quete->carte, $personnage, $etat, $plan['chemin']);
        $arrivee = $resultat['arret'] ?? end($plan['chemin']);

        $etat->update(['position_x' => $arrivee['x'], 'position_y' => $arrivee['y']]);
        $this->sorts->reveillerHeros($personnage);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'repousse' => [
                'personnage_id' => $personnage->id,
                'nom' => $personnage->nom,
                'de' => $depart,
                'vers' => ['x' => (int) $arrivee['x'], 'y' => (int) $arrivee['y']],
                'cases' => abs($arrivee['x'] - $depart['x']) + abs($arrivee['y'] - $depart['y']),
                'declenchements' => $resultat['declenchements'],
            ],
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Le héros que *Unlearn* vise : un lanceur EN VUE à qui il reste un sort à
     * perdre. Le mieux pourvu d'abord — c'est lui qui perd le plus.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     */
    private function cibleOubli(Quete $quete, Collection $enVue): ?EtatPersonnageQuete
    {
        return $enVue
            ->filter(fn (EtatPersonnageQuete $e) => $this->sorts->sortsOubliablesHeros($e->personnage, $quete) !== [])
            ->sortByDesc(fn (EtatPersonnageQuete $e) => count($this->sorts->sortsOubliablesHeros($e->personnage, $quete)))
            ->first();
    }

    /**
     * *Unlearn* (High Mage) : « force them to discard 1 spell card at random.
     * The spell is removed from play for the duration of the quest. » Le même
     * mécanisme que la carte des héros — `OubliSorts`, générique sur la cible —
     * retourné contre un HÉROS lanceur.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadOubli(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $enVue,
        array $acteur,
    ): array {
        $cible = $this->cibleOubli($quete, $enVue);

        if ($cible === null) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $personnage = $cible->personnage;
        $restants = $this->sorts->sortsOubliablesHeros($personnage, $quete);
        $oubli = app(OubliSorts::class);
        $nomOublie = $restants[$oubli->indiceAleatoire($this->des, count($restants))];
        $oubli->oublier($quete, OubliSorts::CIBLE_PERSONNAGE, (int) $personnage->id, OubliSorts::SOURCE_SORT, $nomOublie);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'oubli' => [
                'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
                'sort_oublie' => $nomOublie,
            ],
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * RAISE THE DEAD (Necromancer) — « Cast this spell after a monster has been
     * killed (no action required). The monster is replaced with a skeleton which
     * can move and attack immediately. »
     *
     * Appelé par `MoteurDegats::infligerAMonstre()`, le point de passage UNIQUE
     * de la mort d'un monstre. Lancé par un Nécromancien debout qui garde encore
     * le sort (ni oublié, ni déjà lancé) ; ne coûte pas l'action de son tour.
     * Choix écrits : un Sorcier mort n'est jamais relevé (la quête se termine à
     * sa mort), ni un squelette rendu à un squelette — la carte ne le dit pas,
     * mais « replaced » n'aurait alors aucun effet.
     * Le squelette naît pendant le tour des héros : il agit à la phase suivante
     * des monstres, c'est-à-dire « immediately ».
     *
     * @return array<string, mixed>|null le payload, ou null si rien ne se passe
     */
    public function reactionsALaMort(InstanceMonstre $mort): ?array
    {
        $quete = $mort->quete;
        $groupe = $quete?->groupe;

        if ($quete === null || $groupe === null || $mort->position_x === null
            || $this->aCapacite($mort, 'sorts_uniques') || $mort->monstre->nom_base === 'Squelette') {
            return null;
        }

        foreach ($quete->instancesMonstres()->where('etat', 'actif')->with('monstre')->orderBy('id')->get() as $lanceur) {
            if ($lanceur->id === $mort->id || ! $this->aCapacite($lanceur, 'sorts_uniques')) {
                continue;
            }

            $sort = $this->sortsDisponiblesTous($lanceur, $quete)
                ->first(fn (SortDread $s) => $s->type === Mot::TYPE_REACTION
                    && data_get($s->effet, 'reaction') === 'mort_de_monstre');

            if ($sort === null) {
                continue;
            }

            $squelette = Monstre::query()->where('nom_base', 'Squelette')->orderBy('id')->first();

            if ($squelette === null) {
                return null;
            }

            $this->consommerUsage($lanceur, $quete, $sort);

            $nouveau = InstanceMonstre::create([
                'quete_id' => $quete->id,
                'monstre_id' => $squelette->id,
                'pv_body' => $squelette->pv_body,
                'pv_mind' => $squelette->pv_mind,
                'position_x' => $mort->position_x,
                'position_y' => $mort->position_y,
                'etat' => 'actif',
            ]);
            $this->reinitialiserUsagesInstance($nouveau->setRelation('monstre', $squelette), $quete);

            $payload = [
                'type' => 'sort_dread',
                'sort' => $sort->nom,
                'reaction' => 'mort_de_monstre',
                'sans_action' => true,
                'releve' => [
                    'monstre' => $mort->nomAffiche(),
                    'x' => (int) $mort->position_x,
                    'y' => (int) $mort->position_y,
                    'squelette_id' => $nouveau->id,
                ],
            ];
            Journal::ajouter($groupe, 'action', $payload, [
                'type' => 'monstre', 'id' => $lanceur->id, 'nom' => $lanceur->nomAffiche(),
            ]);

            return $payload;
        }

        return null;
    }

    /**
     * Tous les sorts encore lançables du répertoire, SANS le filtre de palier
     * ni d'utilité — les réactions n'ont pas de choix à faire, seulement une
     * disponibilité (ni oubliées, ni déjà lancées).
     *
     * @return \Illuminate\Support\Collection<int, SortDread>
     */
    private function sortsDisponiblesTous(InstanceMonstre $instance, Quete $quete): \Illuminate\Support\Collection
    {
        $noms = $this->sortsLancables($instance, $quete);

        return $noms === [] ? collect() : SortDread::whereIn('nom', $noms)->get();
    }

    /**
     * Les sorts de RÉACTION que ce lanceur peut jouer MAINTENANT pour ce
     * déclencheur (`effet.reaction`) — la porte de `App\Partie\ReactionsMj`, la
     * couture « le MJ réagit au sort d'un héros » (René, 2026-10-15).
     *
     * Contrairement à `reactionsALaMort()` (réservée aux Sorciers de Morcar, dont
     * le budget EST le répertoire), celle-ci sert aussi les lanceurs à budget
     * d'usages — Sinestra : un sort de réaction coûte donc UN usage, comme tout
     * sort de Dread (`consommerUsage()`), et un lanceur à sec ne réagit plus.
     * Le filtre de palier s'applique (`sortsDisponibles()`), pas l'utilité : une
     * réaction n'a pas de choix à faire, elle a un déclencheur.
     *
     * @return \Illuminate\Support\Collection<int, SortDread>
     */
    public function sortsDeReaction(InstanceMonstre $instance, Quete $quete, string $declencheur): \Illuminate\Support\Collection
    {
        if ($this->usagesRestants($instance, $quete) <= 0) {
            return collect();
        }

        return $this->sortsDisponibles($instance, $quete)
            ->filter(fn (SortDread $s) => $s->type === Mot::TYPE_REACTION
                && data_get($s->effet, 'reaction') === $declencheur)
            ->values();
    }

    /**
     * Dépense l'usage d'un sort de réaction — le même compteur, au même point de
     * passage (`consommerUsage()`), que le sort lancé comme action du tour.
     */
    public function depenserSortDeReaction(InstanceMonstre $instance, Quete $quete, SortDread $sort): void
    {
        $this->consommerUsage($instance, $quete, $sort);
    }

    /**
     * Cette créature VOIT-elle ce héros ? La règle des sorts de Dread (« un sort
     * de Dread exige la vue sur sa cible », figures interposées bloquantes),
     * exposée telle quelle plutôt que réécrite : `ciblesEnVue()` reste son seul
     * corps.
     */
    public function voitLeHeros(Quete $quete, InstanceMonstre $instance, EtatPersonnageQuete $heros): bool
    {
        return $this->ciblesEnVue($quete, $instance, new Collection([$heros]))->isNotEmpty();
    }

    /**
     * Lance UN sort de Dread, nommé, sur UN héros précis, HORS de l'action du lanceur : ni choix
     * de sort, ni usage du budget (`consommerUsage()` n'est pas appelé), ni action consommée. Le
     * *Silencing Snare* de la Deathspinner — « may cast Channel Dread at will on any hero that ends
     * their turn within her line of sight (no action required) » — est la première capacité à
     * l'employer. La résolution est celle de tout sort de la même famille (`lancerSortDread()` :
     * dés, défenses, interceptions de `MoteurDegats`, conditions posées) — jamais une seconde copie
     * des règles du sort. Le payload est `sort_dread`, signé du lanceur : le fil et la table le
     * disent déjà.
     *
     * Rend `null` si le sort n'existe pas au catalogue (une donnée absente ne doit jamais lever en
     * pleine phase de jeu).
     *
     * @return array<string, mixed>|null
     */
    public function lancerSortSurHeros(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $lanceur,
        string $nomSort,
        EtatPersonnageQuete $cible,
    ): ?array {
        $sort = SortDread::query()->where('nom', $nomSort)->first();

        if ($sort === null) {
            return null;
        }

        $seule = new Collection([$cible]);
        $acteur = ['type' => 'monstre', 'id' => $lanceur->id, 'nom' => $lanceur->nomAffiche()];

        return $this->signerLanceur(
            $this->lancerSortDread($groupe, $quete, $lanceur, $sort, $seule, $seule, $acteur),
            $lanceur,
        );
    }

    /**
     * POSSESSION (*Possess*) : « Zargon will move this figure on its next turn.
     * The affected figure may not attack or cast spells. » Joué à la place du
     * héros, comme le Commandement — un tour, puis la condition tombe.
     *
     * Zargon le jette dans la gueule du loup : il avance, avec le déplacement
     * de base du héros (la carte ne donne pas de distance, le d6 de son tour
     * n'a pas été lancé), vers le monstre actif le plus proche, et s'arrête à son
     * contact SANS attaquer. Les pièges de la route se déclenchent (mouvement
     * forcé, `MoteurPieges::repousserFigure()`). Cibles : des HÉROS — alliés et
     * mercenaires ne sont pas visés par les sorts de Dread (nommé, pas oublié).
     *
     * ⚠ Depuis le 2026-10-16 la marche n'est plus écrite ICI : c'est
     * {@see HerosJoueParLeMj}, la couture unique du « MJ joue un héros »
     * (*Dominate* l'utilise aussi), avec le profil {@see ControleMj::possession()}.
     * Cette méthode ne garde que ce qui est à *Possession* : sa condition, son moment
     * (le prochain tour du héros) et son journal.
     *
     * @return array<string, mixed>|null
     */
    public function jouerHerosPossede(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
    ): ?array {
        if (! $this->herosSousCondition($personnage, 'Possédé')) {
            return null;
        }

        $this->retirerConditionHeros($personnage, 'Possédé');

        $payload = app(HerosJoueParLeMj::class)->jouer($groupe, $quete, $personnage, $etat, ControleMj::possession())[0] ?? null;

        if ($payload !== null) {
            Journal::ajouter($groupe, 'action', $payload, ['type' => 'personnage', 'id' => $personnage->id, 'nom' => $personnage->nom]);
        }

        return $payload;
    }

    /**
     * Fuite : téléportation du lanceur sur la case libre la plus éloignée
     * des héros (distance de Manhattan maximale), 1×/rencontre.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadFuite(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        array $acteur,
    ): array {
        $instance->update(['fuite_dread_utilisee' => true]);

        // ⚠ `teleportation` DIT notre divergence plutôt que de la taire. La
        // carte (*Escape*) envoie le lanceur « to a secret destination known
        // only to Zargon […] marked on the quest map » : nos donjons sont
        // procéduraux et ne portent aucun refuge marqué. La seule lecture
        // possible ici est la case libre la plus éloignée des héros, et c'est
        // ce que la donnée déclare — un mot inconnu ne téléporte nulle part
        // plutôt que d'inventer un ailleurs.
        $refuge = data_get($instance->habillage, 'profil_quete.fuite');
        if (is_array($refuge) && isset($refuge['x'], $refuge['y'])) {
            $caseCible = CaseLibre::iciOuProche(
                FabriqueGrille::pour($quete->fresh(), exceptInstanceId: (int) $instance->id),
                (int) $refuge['x'],
                (int) $refuge['y'],
            );
        } else {
            $caseCible = data_get($sort->effet, 'teleportation') === self::FUITE_CASE_ELOIGNEE
                ? $this->caseLaPlusEloignee($quete, $instance, $cibles)
                : null;
        }

        if ($caseCible !== null) {
            $champs = ['position_x' => $caseCible['x'], 'position_y' => $caseCible['y']];
            if (is_array($refuge) && $quete->carte !== null) {
                $salleRefuge = Salles::indexDe((array) ($quete->carte->grille['salles'] ?? []), $caseCible['x'], $caseCible['y']);
                if ($salleRefuge !== null && ! in_array($salleRefuge, $quete->sallesDecouvertes(), true)) {
                    $champs['revele'] = false;
                }
            }
            $instance->update($champs);
        }

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'vers' => $caseCible ?? ['x' => $instance->position_x, 'y' => $instance->position_y],
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    // ------------------------------------------------------------------
    // Capacité Charge
    // ------------------------------------------------------------------

    /**
     * Charge : si le monstre est hors contact mais peut atteindre un héros
     * ce tour (déplacement fixe du catalogue), déplacement + attaque +1 dé.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null null si charge non applicable
     */
    private function tentativeCharge(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
        array $acteur,
    ): ?array {
        $nomMonstre = $instance->nomAffiche();
        $grille = $this->grilleQuete($quete, exceptInstanceId: $instance->id);

        // Agile : ni le mobilier ni les figures ne barrent plus le chemin.
        if ($this->aCapacite($instance, 'agile')) {
            $grille->autoriserFranchissement();
        }

        // Vérifier que le monstre n'est pas déjà adjacent.
        foreach ($cibles as $cible) {
            if ($grille->sontAdjacentes(
                (int) $instance->position_x, (int) $instance->position_y,
                (int) $cible->position_x, (int) $cible->position_y,
            carte: $quete->carte,
        )) {
                return null; // Déjà au contact : pas de charge.
            }
        }

        // Chercher la cible joignable la plus proche.
        $meilleure = null;

        foreach ($cibles as $cible) {
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                $cx = (int) $cible->position_x + $dx;
                $cy = (int) $cible->position_y + $dy;

                // Mare, Brasier : on ne finit pas sa charge dessus.
                if ($grille->arretInterditParTerrain($cx, $cy)) {
                    continue;
                }

                $chemin = $grille->chemin(
                    (int) $instance->position_x, (int) $instance->position_y,
                    $cx, $cy,
                );

                // ⚠ Le budget se compte en POINTS, pas en cases (2026-09-06).
                // `Grille::chemin()` est pondéré depuis la Rivière gelée : il rend
                // le chemin le moins CHER, dont le nombre de cases n'est plus le
                // coût. Comparer `count($chemin)` faisait charger le monstre plus
                // loin que son déplacement ne le permet dès qu'une case coûteuse
                // était sur la route — et choisissait la cible la moins bien
                // placée en croyant la plus proche. Même distinction que celle qui
                // garde `Grille::distance()` géométrique : une case coûteuse reste
                // adjacente, elle est seulement plus chère à franchir.
                $cout = $chemin === null ? null : $grille->coutChemin($chemin);

                if ($chemin !== null && $cout <= (int) $instance->monstre->deplacement) {
                    if ($meilleure === null || $cout < $grille->coutChemin($meilleure[1])) {
                        $meilleure = [$cible, $chemin];
                    }
                }
            }
        }

        if ($meilleure === null) {
            return null; // hors de portée même en chargeant
        }

        [$cible, $chemin] = $meilleure;

        // Déplacement jusqu'à la case adjacente à la cible.
        if (count($chemin) > 0) {
            $arrivee = end($chemin);
            $instance->update(['position_x' => $arrivee['x'], 'position_y' => $arrivee['y']]);
        }

        // Attaque +1 dé.
        $personnage = $cible->personnage;
        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: (int) $instance->monstre->attaque + 1,
            desDefense: $this->sorts->desDefenseHeros($personnage),
            typeDefenseur: TypeFigurine::Heros,
            pvBodyDefenseur: (int) $personnage->pv_body,
        );

        $subis = $this->degats->infligerAHeros(
            $personnage, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_MONSTRE,
            ['monstre' => $nomMonstre, 'charge' => true, 'instance_id' => (int) $instance->id],
        );
        $this->sorts->reveillerHeros($personnage);

        if ((int) $personnage->pv_body === 0 && $subis > 0) {
            $cible->update(['tombe' => true]);
        }

        $payload = [
            'type' => 'charge',
            'monstre' => $nomMonstre,
            'vers' => ['x' => $instance->position_x, 'y' => $instance->position_y],
            'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
            'des_attaque' => (int) $instance->monstre->attaque + 1,
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $subis,
            'pv_body_apres' => (int) $personnage->pv_body,
            'cible_tombee' => (int) $personnage->pv_body === 0 && $subis > 0,
            ...$resultat->pourJournal(),
        ];
        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    // ------------------------------------------------------------------
    // Capacité Draconic Flight (First Light, carte Dragon)
    // ------------------------------------------------------------------

    /**
     * **Draconic Flight** — tour FRACTIONNÉ (First Light, carte Dragon, FL-Q p. 7). Texte exact :
     * « The dragon may take partial movement, perform an action, and then finish its movement. The
     * dragon's powerful wings allow it to move through squares occupied by heroes and monsters, though
     * it cannot end its movement on an occupied square. »
     *
     * UN budget (`deplacement`, en POINTS) coupé en DEUX jambes autour d'UNE action. RÈGLE DE COUPURE,
     * écrite et simple :
     *   1. le moteur suit le trajet d'approche (le plus court, en points, jusqu'à une case libre au
     *      contact d'un héros, figures traversées), case par case, départ inclus ;
     *   2. il COUPE à la PREMIÈRE case libre d'où le tour a une action : un sort lançable D'ICI (le
     *      choix de `choisirSort()`, lu à cette position par `sortALaCase()`), ou, après au moins un
     *      pas, un héros au contact (le coup de vol). Le sort prime, comme dans tout tour de Dread ;
     *   3. l'action jouée, la jambe 2 dépense ce qui reste du budget vers le héros le plus proche et
     *      s'arrête sur la dernière case libre. Après un COUP il n'y a pas de jambe 2 : au contact, on
     *      ne s'éloigne pas de sa proie.
     * Aucune action sur tout le trajet : une seule jambe, sans action, le Dragon avance de ce que le
     * budget lui permet. Déjà au contact dès le départ : rien à traverser, seul un sort peut partir (le
     * coup reste à la résolution normale, comme avant).
     *
     * ⚠ Aucune jambe ne finit sur une case occupée ni interdite à l'arrêt (mare, brasier) : ces cases-là
     * se traversent, elles ne se choisissent pas — `Grille::empriseArretPossible()`, pour TOUTE l'emprise
     * du monstre (le Dragon fait 1 × 2).
     * ⚠ Le sort de chaque case candidate se lit sur un CLONE de l'instance placé là : le Dragon ne bouge
     * en base qu'une fois la coupure retenue, et `choisirSort()` ne voit jamais une position qu'il
     * n'occupe pas.
     *
     * Payloads, à plat et dans l'ordre : jambe 1 (`jambe: 1`), l'action (`sort_dread` signé, ou le coup
     * `vol_draconique`), jambe 2 (`jambe: 2`). Sans action : une seule jambe, `jambe: null`.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles  héros debout (pas de ligne de vue requise pour le coup)
     * @param  array<string, mixed>  $acteur
     * @return list<array<string, mixed>>|null  null = rien à jouer ici
     */
    private function tourDraconique(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles, array $acteur): ?array
    {
        $budget = (int) $instance->monstre->deplacement;
        $e = $instance->monstre->emprise();
        $depart = ['x' => (int) $instance->position_x, 'y' => (int) $instance->position_y];
        $reelle = $this->grilleQuete($quete, exceptInstanceId: $instance->id);

        // Déjà au contact : rien à traverser, et pas question de s'éloigner de sa proie.
        $auContact = $this->heroAuContactDe($reelle, $instance, $cibles, $depart) !== null;
        $chemin = $auContact ? null : $this->cheminDraconique($quete, $instance, $cibles, $depart);
        $pas = $chemin === null ? 0 : $reelle->pasAffordables($chemin, $budget);

        // 2. La coupure : la première case libre d'où le tour a une action.
        $coupure = null;

        for ($c = 0; $c <= $pas; $c++) {
            $case = $c === 0 ? $depart : $chemin[$c - 1];

            if (! $reelle->empriseArretPossible($case['x'], $case['y'], $e['l'], $e['h'])) {
                continue;
            }

            $sort = $this->sortALaCase($groupe, $quete, $instance, $cibles, $case);

            if ($sort !== null) {
                $coupure = ['c' => $c, 'sort' => $sort];

                break;
            }

            // Le coup exige au moins un pas : au départ, un contact se résout comme tout coup au corps à corps.
            $contact = $c === 0 ? null : $this->heroAuContactDe($reelle, $instance, $cibles, $case);

            if ($contact !== null) {
                $coupure = ['c' => $c, 'cible' => $contact];

                break;
            }
        }

        if ($coupure === null) {
            // Rien à faire sur le trajet : une seule jambe, sans action.
            $tronc = $chemin === null ? [] : $this->troncJusquALArret($reelle, $instance, array_slice($chemin, 0, $pas));

            return $tronc === [] ? null : [$this->bougerDraconique($groupe, $instance, $depart, $tronc, null, $acteur)];
        }

        $payloads = [];
        $position = $depart;
        $budgetRestant = $budget;

        // Jambe 1 : jusqu'à la case de coupure. Jamais une jambe vide.
        if ($coupure['c'] > 0) {
            $jambe1 = array_slice($chemin, 0, $coupure['c']);
            $payloads[] = $this->bougerDraconique($groupe, $instance, $position, $jambe1, 1, $acteur);
            $budgetRestant -= $this->grilleQuete($quete, exceptInstanceId: $instance->id)->coutChemin($jambe1);
            $position = ['x' => (int) end($jambe1)['x'], 'y' => (int) end($jambe1)['y']];
        }

        // L'action.
        if (isset($coupure['cible'])) {
            // Le coup de vol : au contact, il n'y a pas de jambe 2.
            $payloads[] = $this->frappeDuVol($groupe, $instance, $coupure['cible'], $acteur);

            return $payloads;
        }

        $sort = $coupure['sort'];

        if ($sort->nom !== $this->sortAVolonte($instance)) {
            $this->consommerUsage($instance, $quete, $sort);
        }

        $payloads[] = $this->lancerSortDread(
            $groupe, $quete, $instance, $sort, $cibles, $this->ciblesEnVue($quete, $instance, $cibles), $acteur,
        );

        // Jambe 2 : ce qui reste du budget, vers le héros le plus proche. Rien si l'on est déjà au contact.
        $grilleApres = $this->grilleQuete($quete, exceptInstanceId: $instance->id);

        if ($budgetRestant > 0 && $this->heroAuContactDe($grilleApres, $instance, $cibles, $position) === null) {
            $chemin2 = $this->cheminDraconique($quete, $instance, $cibles, $position);
            $tronc2 = $chemin2 === null ? [] : $this->troncJusquALArret(
                $grilleApres,
                $instance,
                array_slice($chemin2, 0, $grilleApres->pasAffordables($chemin2, $budgetRestant)),
            );

            if ($tronc2 !== []) {
                $payloads[] = $this->bougerDraconique($groupe, $instance, $position, $tronc2, 2, $acteur);
            }
        }

        return $payloads;
    }

    /**
     * Le sort que ce tour lancerait DEPUIS la case `$case`, ou `null`. C'est le choix de
     * `jouerTourDreadBrut()` — `choisirSort()`, puis le compteur d'usages et le « à volonté » — lu à une
     * position d'essai. L'instance clonée n'est jamais sauvée.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array{x: int, y: int}  $case
     */
    private function sortALaCase(Groupe $groupe, Quete $quete, InstanceMonstre $instance, Collection $cibles, array $case): ?SortDread
    {
        $essai = clone $instance;
        $essai->position_x = $case['x'];
        $essai->position_y = $case['y'];

        $sort = $this->choisirSort($groupe, $quete, $essai, $cibles, $this->ciblesEnVue($quete, $essai, $cibles));

        if ($sort !== null && $this->usagesRestants($instance, $quete) <= 0 && $sort->nom !== $this->sortAVolonte($instance)) {
            return null; // compteur à sec, et ce n'est pas le sort gratuit
        }

        return $sort;
    }

    /**
     * Le premier héros debout au contact de l'emprise du Dragon posée en `$case`, ou `null`. Même notion
     * que partout ailleurs (orthogonal), étendue à l'emprise : une grande figure touche un héros dès qu'il
     * jouxte l'une de ses cases (`Grille::adjacenteAEmprise()`).
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array{x: int, y: int}  $case
     */
    private function heroAuContactDe(Grille $grille, InstanceMonstre $instance, Collection $cibles, array $case): ?EtatPersonnageQuete
    {
        $e = $instance->monstre->emprise();

        return $cibles->first(fn (EtatPersonnageQuete $c) => $c->position_x !== null
            && $grille->adjacenteAEmprise($case['x'], $case['y'], $e['l'], $e['h'], (int) $c->position_x, (int) $c->position_y));
    }

    /**
     * Le trajet d'approche : le plus COURT en points jusqu'à une case libre au contact d'un héros, en
     * traversant les figures (`autoriserFranchissementFigures()`, le mode de Patinage). Une destination
     * doit accueillir TOUTE l'emprise (`empriseArretPossible()`), sinon elle n'est pas candidate. `null`
     * si aucune n'est accessible, `[]` n'apparaît jamais (une case déjà visée n'a rien à traverser).
     *
     * ⚠ Trajet de l'ANCRE, comme pour toutes les grandes figures (`ResolveurTour`, « simplification
     * assumée ») : l'emprise se vérifie à chaque case d'arrêt, jamais pendant le trajet.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array{x: int, y: int}  $depart
     * @return list<array{x: int, y: int}>|null
     */
    private function cheminDraconique(Quete $quete, InstanceMonstre $instance, Collection $cibles, array $depart): ?array
    {
        $e = $instance->monstre->emprise();
        $reelle = $this->grilleQuete($quete, exceptInstanceId: $instance->id);
        $vol = $this->grilleQuete($quete, exceptInstanceId: $instance->id);
        $vol->autoriserFranchissementFigures();

        $meilleur = null;
        $meilleurCout = null;

        foreach ($cibles as $cible) {
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                $cx = (int) $cible->position_x + $dx;
                $cy = (int) $cible->position_y + $dy;

                if (! $reelle->empriseArretPossible($cx, $cy, $e['l'], $e['h'])) {
                    continue;
                }

                $chemin = $vol->chemin($depart['x'], $depart['y'], $cx, $cy);

                // null : inaccessible même en traversant. [] : déjà sur la case visée.
                if ($chemin === null || $chemin === []) {
                    continue;
                }

                $cout = $vol->coutChemin($chemin);

                if ($meilleurCout === null || $cout < $meilleurCout) {
                    $meilleur = $chemin;
                    $meilleurCout = $cout;
                }
            }
        }

        return $meilleur;
    }

    /**
     * Le tronçon d'un trajet qui s'ARRÊTE sur la dernière case où le Dragon peut finir (emprise libre, hors
     * mare et brasier). `[]` s'il n'en est aucune : il reste alors sur place. Même recul que le Patinage
     * (`derniereCaseFranchissable()`), mais sur l'emprise entière.
     *
     * @param  list<array{x: int, y: int}>  $prefixe
     * @return list<array{x: int, y: int}>
     */
    private function troncJusquALArret(Grille $grille, InstanceMonstre $instance, array $prefixe): array
    {
        $e = $instance->monstre->emprise();

        for ($i = count($prefixe) - 1; $i >= 0; $i--) {
            if ($grille->empriseArretPossible((int) $prefixe[$i]['x'], (int) $prefixe[$i]['y'], $e['l'], $e['h'])) {
                return array_slice($prefixe, 0, $i + 1);
            }
        }

        return [];
    }

    /**
     * Une jambe du Dragon : le déplacement est écrit en base, journalisé, et rendu avec son trajet case par
     * case — la table le joue comme une marche de monstre (`ResolveurTour::animerTrajetsDread()`).
     *
     * @param  array{x: int, y: int}  $depart
     * @param  list<array{x: int, y: int}>  $chemin  cases réellement parcourues ; la dernière est l'arrivée
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function bougerDraconique(Groupe $groupe, InstanceMonstre $instance, array $depart, array $chemin, ?int $jambe, array $acteur): array
    {
        $arrivee = end($chemin);
        $vers = ['x' => (int) $arrivee['x'], 'y' => (int) $arrivee['y']];

        $instance->update(['position_x' => $vers['x'], 'position_y' => $vers['y']]);

        $payload = [
            'type' => 'deplacement_monstre',
            'id' => (int) $instance->id,
            'monstre' => $instance->nomAffiche(),
            'depart' => $depart,
            'chemin' => array_map(fn (array $c) => ['x' => (int) $c['x'], 'y' => (int) $c['y']], $chemin),
            'vers' => $vers,
            'vol' => true,
            'jambe' => $jambe,
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Le COUP de Draconic Flight : une attaque du Dragon sur le héros qu'il vient de rejoindre, sans bonus
     * d'attaque (la carte n'en donne aucun). Le déplacement n'est PAS dans ce payload : il est dans la
     * jambe 1 (`bougerDraconique()`).
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function frappeDuVol(Groupe $groupe, InstanceMonstre $instance, EtatPersonnageQuete $cible, array $acteur): array
    {
        $nomMonstre = $instance->nomAffiche();
        $personnage = $cible->personnage;
        $resultat = (new Combat($this->des))->resoudreAttaque(
            desAttaque: $instance->attaqueEffective(),
            desDefense: $this->sorts->desDefenseHeros($personnage),
            typeDefenseur: TypeFigurine::Heros,
            pvBodyDefenseur: (int) $personnage->pv_body,
        );

        $subis = $this->degats->infligerAHeros(
            $personnage, $resultat->degats, MoteurDegats::SOURCE_ATTAQUE_MONSTRE,
            ['monstre' => $nomMonstre, 'vol_draconique' => true, 'instance_id' => (int) $instance->id],
        );
        $this->sorts->reveillerHeros($personnage);

        if ((int) $personnage->pv_body === 0 && $subis > 0) {
            $cible->update(['tombe' => true]);
        }

        $payload = [
            'type' => 'vol_draconique',
            'instance_id' => (int) $instance->id,
            'monstre' => $nomMonstre,
            'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
            'touches' => $resultat->touches,
            'boucliers' => $resultat->boucliers,
            'degats' => $subis,
            'pv_body_apres' => (int) $personnage->pv_body,
            'cible_tombee' => (int) $personnage->pv_body === 0 && $subis > 0,
            ...$resultat->pourJournal(),
        ];
        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    // ------------------------------------------------------------------
    // Internals — invocation de sbires
    // ------------------------------------------------------------------

    /**
     * Fait apparaître une composition de sbires sur les cases libres adjacentes
     * au lanceur.
     *
     * ⚠ La composition est un `nom => nombre` — pas une liste de noms plus un
     * compte. Les quatre cartes d'invocation mélangent les espèces (« 3
     * skeletons, 2 zombies »), ce que l'ancienne signature ne pouvait pas dire :
     * elle prenait la PREMIÈRE créature trouvée et la répétait.
     *
     * ⚠ Et la recherche ne filtre plus sur `tier = base` : le *Loup géant* est
     * un sous-boss, et *Summon Wolves* en appelle jusqu'à trois. Le filtre
     * aurait fait tomber le sort dans son repli et invoqué des gobelins.
     *
     * Les nouveaux venus sont réarmés (`reinitialiserUsagesInstance`) : un
     * spectre invoqué sait canaliser l'Effroi, comme celui qui l'a appelé.
     *
     * @param  array<string, int>  $composition
     * @return list<array{monstre: string, x: int, y: int}>
     */
    private function invoquerSbires(
        Quete $quete,
        InstanceMonstre $lanceur,
        array $composition,
        ?array $casesImposees = null,
    ): array {
        $lanceur->update(['invocation_dread_utilisee' => true]);

        $casesLibres = $casesImposees ?? $this->casesLibresAdjacentes($quete, $lanceur);
        $invoques = [];
        $i = 0;

        foreach ($composition as $nom => $nombre) {
            $catalogue = Monstre::query()->where('nom_base', $nom)->orderBy('id')->first();

            // Repli : n'importe quel monstre de base plutôt que rien — une
            // donnée de référence manquante ne doit pas annuler le sort en
            // silence.
            $catalogue ??= Monstre::query()->where('tier', 'base')->orderBy('id')->first();

            if ($catalogue === null) {
                continue;
            }

            for ($n = 0; $n < (int) $nombre && isset($casesLibres[$i]); $n++, $i++) {
                $invoques[] = $this->poserSbire($quete, $catalogue, $casesLibres[$i]);
            }
        }

        return $invoques;
    }

    /**
     * Le sort tire-t-il des figures NEUVES (une table ou un renfort fixe) ? Une réanimation relève des morts : ce n'en est pas
     * une. Lu par la validation de l'effet de note `invoquer` et par la liste que l'écran du constructeur propose.
     */
    public static function invocationPure(SortDread $sort): bool
    {
        return $sort->type === Mot::TYPE_INVOCATION && data_get($sort->effet, 'reanime') === null;
    }

    /**
     * Un sort d'INVOCATION lancé sans figure sur le plateau (lot E2, *Prophecy of Telor* q. 7 à 11 : Melar, l'esprit du
     * talisman, « may immediately cast Summon Orcs ») : la MÊME table (`compositionInvoquee()`) et la même pose
     * (`poserSbire()`) que le sort d'une figure, mais au plus près de la case (x, y) — `CaseLibre::proche()`, relu à
     * chaque figure : celle qui vient de naître occupe sa case. Une figure sans place ne paraît pas.
     *
     * @return array{de: int|null, invoques: list<array{monstre: string, x: int, y: int, instance_id: int}>}
     */
    public function invoquerPres(Quete $quete, SortDread $sort, int $x, int $y): array
    {
        $fixe = (array) data_get($sort->effet, 'invoque', []);
        $de = $fixe === [] ? $this->des->d6() : null;
        $invoques = [];

        foreach ($this->compositionInvoquee($sort, $de ?? 0) as $nom => $nombre) {
            $catalogue = Monstre::query()->where('nom_base', $nom)->orderBy('id')->first();

            if ($catalogue === null) {
                continue;
            }

            for ($n = 0; $n < (int) $nombre; $n++) {
                $case = CaseLibre::proche(FabriqueGrille::pour($quete->fresh()), $x, $y);

                if ($case === null) {
                    break 2; // plus aucune place alentour : le reste du renfort ne paraît pas
                }

                $invoques[] = $this->poserSbire($quete, $catalogue, $case);
            }
        }

        return ['de' => $de, 'invoques' => $invoques];
    }

    /**
     * Une créature invoquée, posée et réarmée — le seul endroit qui crée un sbire de sort d'invocation.
     *
     * @param  array{x: int, y: int}  $case
     * @return array{monstre: string, x: int, y: int, instance_id: int}
     */
    private function poserSbire(Quete $quete, Monstre $catalogue, array $case): array
    {
        $sbire = InstanceMonstre::create([
            'quete_id' => $quete->id,
            'monstre_id' => $catalogue->id,
            'pv_body' => $catalogue->pv_body,
            'pv_mind' => $catalogue->pv_mind,
            'position_x' => $case['x'],
            'position_y' => $case['y'],
            'etat' => 'actif',
        ]);
        $this->reinitialiserUsagesInstance($sbire->setRelation('monstre', $catalogue), $quete);

        return ['monstre' => $sbire->nomAffiche(), 'x' => $case['x'], 'y' => $case['y'], 'instance_id' => (int) $sbire->id];
    }

    // ------------------------------------------------------------------
    // Internals — conditions des héros
    // ------------------------------------------------------------------

    /**
     * Pose une condition du catalogue sur un héros (via personnage_conditions).
     * Si duree = 0, utilise la duree_defaut du catalogue.
     */
    private function poserConditionHeros(
        Personnage $personnage,
        string $nomCondition,
        ?int $duree,
        string $source,
    ): void {
        $condition = Condition::where('nom', $nomCondition)->first();

        if ($condition === null || Competence::resisteA($personnage, $nomCondition)) {
            return; // condition inconnue, ou résistance nommée (Sang robuste vs Empoisonné)
        }

        // ⚠ `null` = « prends la durée du catalogue » ; un ENTIER, zéro compris,
        // est une consigne explicite. La signature était `int` avec « 0 = valeur
        // par défaut », ce qui rendait « sans compteur » INEXPRIMABLE — or c'est
        // exactement ce que réclame une condition dont la sortie est une
        // rupture. *Paralysé* porte `duree_defaut: 3` pour la Flamme hypnotique
        // des héros ; la *Nuée d'Effroi*, elle, ne finit que sur un 6, et un
        // compteur de trois tours l'aurait levée dans le dos de la carte.
        $duree ??= (int) $condition->duree_defaut;

        $personnage->conditions()->attach($condition->id, [
            'duree' => $duree,
            'source' => $source,
        ]);
    }

    /** Retire toutes les lignes d'une condition par son nom. */
    public function retirerConditionHeros(Personnage $personnage, string $nomCondition): void
    {
        $ids = Condition::where('nom', $nomCondition)->pluck('id');

        DB::table('personnage_conditions')
            ->where('personnage_id', $personnage->id)
            ->whereIn('condition_id', $ids)
            ->delete();
    }

    // ------------------------------------------------------------------
    // Internals — Régénération
    // ------------------------------------------------------------------

    /**
     * Applique la régénération et retourne le payload si des PV ont été
     * récupérés, null sinon (déjà au max).
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    public function appliquerRegeneration(
        Groupe $groupe,
        InstanceMonstre $instance,
        array $acteur,
    ): ?array {
        $maxPv = $instance->pvBodyMax();
        $avant = (int) $instance->pv_body;

        if ($avant >= $maxPv) {
            return null; // déjà au max
        }

        $apres = min($maxPv, $avant + 1);
        $instance->update(['pv_body' => $apres]);

        $payload = [
            'type' => 'regeneration',
            'monstre' => $instance->nomAffiche(),
            'pv_avant' => $avant,
            'pv_apres' => $apres,
        ];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    // ------------------------------------------------------------------
    // Internals — géométrie
    // ------------------------------------------------------------------

    /**
     * Case libre la plus éloignée des héros (distance de Manhattan max).
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return array{x: int, y: int}|null
     */
    private function caseLaPlusEloignee(
        Quete $quete,
        InstanceMonstre $instance,
        Collection $cibles,
    ): ?array {
        $cases = $quete->carte?->grille['cases'] ?? [];
        $hauteur = count($cases);
        $largeur = isset($cases[0]) ? count($cases[0]) : 0;

        if ($hauteur === 0 || $largeur === 0) {
            return null;
        }

        // Occupées (hors le lanceur lui-même). Un héros hors du plateau (mode classique) n'occupe aucune case.
        $occupees = [];
        foreach ($quete->etatsPersonnages()->whereNotNull('position_x')->get() as $etat) {
            $occupees["{$etat->position_x},{$etat->position_y}"] = true;
        }
        foreach ($quete->instancesMonstres()->where('etat', 'actif')->get() as $m) {
            if ($m->id !== $instance->id) {
                $occupees["{$m->position_x},{$m->position_y}"] = true;
            }
        }

        $meilleure = null;
        $maxDist = -1;

        for ($y = 0; $y < $hauteur; $y++) {
            for ($x = 0; $x < $largeur; $x++) {
                $type = $cases[$y][$x] ?? 'm';

                if ($type === 'm' || isset($occupees["{$x},{$y}"])) {
                    continue;
                }

                // Distance minimale aux héros.
                $distMin = PHP_INT_MAX;
                foreach ($cibles as $cible) {
                    $d = abs($x - (int) $cible->position_x) + abs($y - (int) $cible->position_y);
                    $distMin = min($distMin, $d);
                }

                if ($distMin > $maxDist) {
                    $maxDist = $distMin;
                    $meilleure = ['x' => $x, 'y' => $y];
                }
            }
        }

        return $meilleure;
    }

    /**
     * Cases libres orthogonalement adjacentes au lanceur, pour y poser des
     * sbires. Passe par la grille — donc par le mobilier, les figures et les
     * portes — au lieu de relire `carte.grille['cases']` à la main : la boucle
     * maison faisait apparaître un squelette sur une table, et sur un héros à
     * terre.
     *
     * ⚠ Autour de TOUTE l'emprise du lanceur, jamais sur elle (2026-10-31, Magrian à deux cases) : la grille exclut le
     * lanceur, donc sa seconde case y passe pour libre — un spectre y apparaissait. Pour une case, l'ordre est celui
     * d'avant (droite, gauche, bas, haut).
     *
     * @return list<array{x: int, y: int}>
     */
    private function casesLibresAdjacentes(Quete $quete, InstanceMonstre $lanceur): array
    {
        $grille = $this->grilleQuete($quete, exceptInstanceId: $lanceur->id);
        $siennes = $this->casesDuLanceur($grille, $lanceur);
        $vues = [];
        $libres = [];

        foreach ($siennes as [$cx, $cy]) {
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                $x = $cx + $dx;
                $y = $cy + $dy;

                if (isset($siennes["{$x},{$y}"]) || isset($vues["{$x},{$y}"])) {
                    continue;
                }
                $vues["{$x},{$y}"] = true;

                if ($grille->estTraversable($x, $y)) {
                    $libres[] = ['x' => $x, 'y' => $y];
                }
            }
        }

        return $libres;
    }

    /**
     * Les cases que la figure occupe, clé « x,y » → [x, y], ancre en tête.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function casesDuLanceur(Grille $grille, InstanceMonstre $lanceur): array
    {
        $e = $lanceur->monstre?->emprise() ?? ['l' => 1, 'h' => 1];
        $cases = [];

        foreach ($grille->cellulesEmprise((int) $lanceur->position_x, (int) $lanceur->position_y, $e['l'], $e['h']) as $c) {
            $cases["{$c['x']},{$c['y']}"] = [(int) $c['x'], (int) $c['y']];
        }

        return $cases;
    }

    /**
     * Chemin (BFS) d'une case vers une case ADJACENTE à une autre — de quoi
     * venir au contact sans occuper la case visée.
     *
     * ⚠ Publique et nommée sur ce qu'elle fait depuis le 2026-09-04 : la
     * *Baguette d'Os* fait marcher des squelettes vers un autre monstre, ce que
     * `cheminVersHeros` prétendait ne pas savoir faire alors que le calcul est
     * le même. Une seconde copie aurait dérivé.
     *
     * @return list<array{x: int, y: int}>|null
     */
    public function cheminVersCaseAdjacente(Grille $grille, int $dx, int $dy, int $ax, int $ay): ?array
    {
        // On cherche le chemin vers une case adjacente à la cible.
        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$ddx, $ddy]) {
            $cx = $ax + $ddx;
            $cy = $ay + $ddy;
            $chemin = $grille->chemin($dx, $dy, $cx, $cy);

            if ($chemin !== null) {
                return $chemin;
            }
        }

        return null;
    }

    /**
     * Allié adjacent OU, à défaut, allié le plus proche pour le Commandement.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $allies
     * @return array{0: Personnage, 1: EtatPersonnageQuete, 2: bool}|null [personnage, etat, adjacent]
     */
    private function allieAdjacentOuPlusProche(
        Groupe $groupe,
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        Collection $allies,
    ): ?array {
        if ($allies->isEmpty()) {
            return null;
        }

        // Cherche un allié adjacent.
        foreach ($allies as $allieEtat) {
            if (Grille::sontAdjacentes(
                (int) $etat->position_x, (int) $etat->position_y,
                (int) $allieEtat->position_x, (int) $allieEtat->position_y,
            carte: $quete->carte,
        )) {
                return [$allieEtat->personnage, $allieEtat, true];
            }
        }

        // Allié le plus proche (distance de Manhattan).
        $plusProche = $allies
            ->sortBy(fn (EtatPersonnageQuete $a) => abs((int) $etat->position_x - (int) $a->position_x)
                + abs((int) $etat->position_y - (int) $a->position_y)
            )
            ->first();

        return $plusProche !== null ? [$plusProche->personnage, $plusProche, false] : null;
    }

    /**
     * Grille tactique de la quête. Simple délégation à `FabriqueGrille::pour()`,
     * la source de vérité UNIQUE de l'occupation et de l'opacité. Ce moteur
     * tenait sa propre boucle : elle ignorait le MOBILIER (doc 17) — un boss
     * chargeait à travers une bibliothèque et la Fuite le téléportait dans une
     * table — et comptait les héros TOMBÉS comme des obstacles, alors qu'on
     * les enjambe (C4).
     */
    private function grilleQuete(
        Quete $quete,
        ?int $exceptPersonnageId = null,
        ?int $exceptInstanceId = null,
    ): Grille {
        return FabriqueGrille::pour($quete, $exceptPersonnageId, $exceptInstanceId);
    }

    // ------------------------------------------------------------------
    // Wizards of Morcar — Orc Warcaster et Artificer (vague 2B, 2026-10-08)
    // ------------------------------------------------------------------
    //
    // Cinq mécaniques que le catalogue n'avait pas, chacune lue ICI et testée en
    // jeu (`SortsMorcarOrcsArtificeTest`) : le buff de zone pour une FACTION
    // (*Shield of Protection*, *Sharpen Blades*), le tour double d'une tierce
    // figure (*Orc Berserker*), les jetons d'ombre qui absorbent un coup entier
    // (*Scrolls of Morcar*), le bonus d'attaque qui se brise sur un coup sans
    // effet (*Hammer of Ruin*) et le drain (*Leach Life*) — plus la réaction à
    // 0 PV (*Beseech Dread Powers!*). Les quatre invocations (*Call Orcs*,
    // *Call Goblins*, *Conjure Golem*, *Summon Dreadshifter*) réutilisent
    // l'invocation fixe `invoque` + `invoque_en_vue` de *Call Skeletons*.

    /**
     * La créature appartient-elle à la FACTION nommée ? Déléguée au point de passage
     * unique, `InstanceMonstre::estDeFaction()` — lue aussi par l'effet global de quête.
     */
    private function estDeFaction(InstanceMonstre $m, string $faction): bool
    {
        return $m->estDeFaction($faction);
    }

    /** Une créature peut-elle encore AGIR (ni endormie, ni paralysée, ni passant son tour) ? */
    public function peutAgir(InstanceMonstre $m): bool
    {
        return $m->etat === 'actif' && $m->revele && $m->controle_par === null
            && ! $this->sorts->monstreA($m, MoteurSorts::MONSTRE_ENDORMI)
            && ! $this->sorts->monstreA($m, MoteurSorts::MONSTRE_PARALYSE)
            && ! $this->sorts->monstreA($m, MoteurSorts::MONSTRE_SAUTE_TOUR);
    }

    /**
     * Les membres de la faction qui partagent la SALLE du lanceur (lui exclu).
     *
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    private function membresDeFaction(Quete $quete, InstanceMonstre $lanceur, string $faction): \Illuminate\Support\Collection
    {
        $index = [];

        foreach ($this->casesDeLaSalle($quete, $lanceur) as $c) {
            $index[$c['x'].':'.$c['y']] = true;
        }

        return $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)->with('monstre')->get()
            ->filter(fn (InstanceMonstre $m) => $m->id !== $lanceur->id
                && $m->position_x !== null
                && isset($index[(int) $m->position_x.':'.(int) $m->position_y])
                && $this->estDeFaction($m, $faction))
            ->values();
    }

    /**
     * Qui reçoit le buff de faction : les membres de la salle, plus le lanceur
     * quand la carte le dit (« the spellcaster AND all Orcs » — *Shield of
     * Protection* ; *Sharpen Blades* ne parle que des Orcs).
     *
     * @param  array<string, mixed>  $buff
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    private function destinatairesDuBuff(array $buff, Quete $quete, InstanceMonstre $lanceur): \Illuminate\Support\Collection
    {
        $membres = $this->membresDeFaction($quete, $lanceur, (string) ($buff['faction'] ?? ''));

        return ! empty($buff['inclut_lanceur']) ? $membres->prepend($lanceur)->values() : $membres;
    }

    /**
     * *Orc Berserker* — « an Orc they can see […] This spell may not be cast on
     * an Orc that has already moved or attacked » : une créature de la faction,
     * EN VUE du lanceur, capable d'agir, qui n'a pas encore joué dans la phase en
     * cours (`$monstresDejaJoues`). La plus proche des héros d'abord : c'est celle
     * dont deux tours comptent le plus.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     */
    private function cibleDoubleTour(SortDread $sort, Quete $quete, InstanceMonstre $instance, Collection $cibles): ?InstanceMonstre
    {
        if ($cibles->isEmpty() || $instance->position_x === null) {
            return null;
        }

        $faction = (string) data_get($sort->effet, 'double_tour.faction', '');
        $grille = $this->grilleQuete($quete, exceptInstanceId: $instance->id);
        $lx = (int) $instance->position_x;
        $ly = (int) $instance->position_y;

        $ecart = fn (InstanceMonstre $m): int => (int) $cibles->min(
            fn (EtatPersonnageQuete $c) => abs((int) $m->position_x - (int) $c->position_x)
                + abs((int) $m->position_y - (int) $c->position_y),
        );

        return $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)->with('monstre')
            ->orderBy('id')->get()
            ->filter(fn (InstanceMonstre $m) => $m->id !== $instance->id
                && $m->position_x !== null
                && $this->estDeFaction($m, $faction)
                && $this->peutAgir($m)
                && ! in_array((int) $m->id, $this->monstresDejaJoues, true)
                && $grille->ligneDeVue($lx, $ly, (int) $m->position_x, (int) $m->position_y, figuresBloquent: true))
            ->sortBy(fn (InstanceMonstre $m) => [$ecart($m), (int) $m->id])
            ->first();
    }

    /**
     * Le renfort sert-il à quelqu'un MAINTENANT ? Filtre dur, lu par le choix ET
     * par la résolution : un buff que tout le monde porte déjà, ou un tour double
     * sans orque éligible, brûlerait un sort pour rien.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     */
    private function renfortUtilisable(SortDread $sort, Quete $quete, InstanceMonstre $instance, Collection $cibles, Collection $enVue): bool
    {
        // Renforcer des alliés quand aucun ennemi n'est en vue n'a pas de sens.
        if ($enVue->isEmpty()) {
            return false;
        }

        $buff = data_get($sort->effet, 'buff_faction');

        if (is_array($buff)) {
            $cle = isset($buff['defense']) ? 'buff_defense' : 'buff_attaque';

            return $this->destinatairesDuBuff($buff, $quete, $instance)
                ->contains(fn (InstanceMonstre $m) => $m->etatDread($cle) === null);
        }

        return data_get($sort->effet, 'double_tour') !== null
            && $this->cibleDoubleTour($sort, $quete, $instance, $cibles) !== null;
    }

    /**
     * *Shield of Protection*, *Sharpen Blades* (buff de faction) et *Orc
     * Berserker* (double tour).
     *
     * Le buff est un ÉTAT durable de chaque bénéficiaire (`habillage.dread_etat`,
     * `{par: id du lanceur, des: n}`), lu par `InstanceMonstre::attaqueEffective()`
     * / `defenseEffective()` — le seul endroit qui compose les dés d'un monstre.
     * Il tombe au début du prochain tour du LANCEUR (défense) ou à l'ouverture du
     * round suivant (attaque, « this turn only »).
     *
     * Le tour double ne joue rien ici : le payload porte `activation_immediate`
     * avec l'id DEUX fois, et `ResolveurTour::phaseMonstres()` joue la créature
     * à la suite du lanceur, puis la saute quand la boucle l'atteint.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadRenfort(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        Collection $enVue,
        array $acteur,
    ): array {
        $buff = data_get($sort->effet, 'buff_faction');

        if (is_array($buff)) {
            $volee = isset($buff['defense']) ? 'defense' : 'attaque';
            $des = (int) ($buff['defense'] ?? $buff['attaque'] ?? 0);
            $noms = [];

            foreach ($this->destinatairesDuBuff($buff, $quete, $instance) as $m) {
                $m->poserEtatDread($volee === 'defense' ? 'buff_defense' : 'buff_attaque', ['par' => (int) $instance->id, 'des' => $des]);
                $noms[] = $m->nomAffiche();
            }

            $payload = [
                'type' => 'sort_dread',
                'sort' => $sort->nom,
                'renforts' => [
                    'creatures' => $noms,
                    'volee' => $volee,
                    'des' => $des,
                    'duree' => (string) ($buff['duree'] ?? ''),
                ],
            ];
        } else {
            $orque = $this->cibleDoubleTour($sort, $quete, $instance, $cibles);

            if ($orque === null) {
                return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
            }

            $payload = [
                'type' => 'sort_dread',
                'sort' => $sort->nom,
                'double_tour' => ['monstre' => $orque->nomAffiche(), 'instance_id' => (int) $orque->id],
                'activation_immediate' => [(int) $orque->id, (int) $orque->id],
            ];
        }

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * *Scrolls of Morcar* / *Hammer of Ruin* : le lanceur peut-il les poser — et
     * ne les porte-t-il pas déjà ? (« The Spellcaster keeps this spell face up » :
     * un seul exemplaire à la fois.)
     *
     * @param  Collection<int, EtatPersonnageQuete>  $enVue
     */
    private function ameliorationUtilisable(SortDread $sort, InstanceMonstre $instance, Collection $enVue): bool
    {
        if ($enVue->isEmpty()) {
            return false;
        }

        if (data_get($sort->effet, 'jetons_ombre') !== null) {
            return (int) $instance->etatDread('jetons_ombre', 0) === 0;
        }

        if (data_get($sort->effet, 'bonus_attaque') !== null) {
            return (int) $instance->etatDread('bonus_attaque', 0) === 0;
        }

        return false;
    }

    /**
     * Pose l'état : trois jetons d'ombre (*Scrolls of Morcar*), ou deux dés
     * d'attaque qui se briseront sur un coup sans effet (*Hammer of Ruin*).
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadAmelioration(Groupe $groupe, InstanceMonstre $instance, SortDread $sort, array $acteur): array
    {
        $payload = ['type' => 'sort_dread', 'sort' => $sort->nom, ...$this->poserAmelioration($instance, $sort)];

        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * L'ÉTAT d'une amélioration posée sur le lanceur — le seul endroit qui l'écrit : le sort lancé en jeu
     * (`sortDreadAmelioration()`), et le sort DÉJÀ lancé au départ d'une quête construite (lot E2, *Wizards of Morcar* q. 7 D,
     * q. 10 D : « with Hammer of Ruin and Scrolls of Morcar already cast on her », profil `sorts_actifs`).
     *
     * @return array{amelioration?: array<string, mixed>}
     */
    public function poserAmelioration(InstanceMonstre $instance, SortDread $sort): array
    {
        $payload = [];

        if (($jetons = data_get($sort->effet, 'jetons_ombre')) !== null) {
            $instance->poserEtatDread('jetons_ombre', (int) $jetons);
            $payload['amelioration'] = ['jetons_ombre' => (int) $jetons];
        }

        if (($bonus = data_get($sort->effet, 'bonus_attaque')) !== null) {
            $instance->poserEtatDread('bonus_attaque', (int) $bonus);
            $payload['amelioration'] = [
                'bonus_attaque' => (int) $bonus,
                'se_brise_sans_degat' => (bool) data_get($sort->effet, 'se_brise_sans_degat', false),
            ];
        }

        return $payload;
    }

    /**
     * *Scrolls of Morcar* : « When the Spellcaster takes any amount of damage,
     * remove 1 shadow token INSTEAD. The spell is broken after the last shadow
     * token is removed. » Appelé par `MoteurDegats::infligerAMonstre()`, le point
     * de passage unique des coups portés à un monstre : le coup est absorbé EN
     * ENTIER, quel que soit son montant, et coûte un jeton.
     *
     * @return array{jetons_restants: int}|null `null` si le lanceur n'a aucun jeton
     */
    public function absorberParJeton(InstanceMonstre $instance): ?array
    {
        $jetons = (int) $instance->etatDread('jetons_ombre', 0);

        if ($jetons <= 0) {
            return null;
        }

        $restants = $jetons - 1;
        $instance->poserEtatDread('jetons_ombre', $restants > 0 ? $restants : null);

        $groupe = $instance->quete?->groupe;

        if ($groupe !== null) {
            Journal::ajouter($groupe, 'action', [
                'type' => 'effet_dread',
                'mecanique' => 'jetons_ombre',
                'texte' => $instance->nomAffiche().' — un jeton d\'ombre absorbe le coup'
                    .($restants > 0 ? " ({$restants} restant".($restants > 1 ? 's' : '').')' : ' ; le dernier s\'éteint, les Parchemins de Morcar sont brisés'),
                'ton' => 'pare',
                'jetons_restants' => $restants,
            ], ['type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche()]);
        }

        return ['jetons_restants' => $restants];
    }

    /**
     * *Hammer of Ruin* : « If an attack from the spellcaster does not result in
     * the enemy losing at least 1 Body Point, the spell is broken. » Appelé après
     * chaque attaque du lanceur avec les PV RÉELLEMENT retirés (réductions de
     * talent comprises) — jamais les dégâts annoncés par le jet.
     *
     * @return array<string, mixed>|null
     */
    public function apresAttaqueDuLanceur(InstanceMonstre $instance, int $pvRetires): ?array
    {
        if ((int) $instance->etatDread('bonus_attaque', 0) <= 0 || $pvRetires >= 1) {
            return null;
        }

        $instance->poserEtatDread('bonus_attaque', null);

        $payload = [
            'type' => 'effet_dread',
            'mecanique' => 'se_brise_sans_degat',
            'texte' => $instance->nomAffiche().' — le coup n\'a rien retiré : le Marteau de la Ruine se brise',
            'ton' => 'echec',
        ];

        $groupe = $instance->quete?->groupe;

        if ($groupe !== null) {
            Journal::ajouter($groupe, 'action', $payload, ['type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche()]);
        }

        return $payload;
    }

    /**
     * Les figures que *Leach Life* attrape — SEUL point de passage du choix ET de
     * la résolution : « each OTHER figure in the same room or corridor », donc les
     * héros debout ET les créatures du lanceur (la carte ne les épargne pas).
     * Le sort n'est retenu que si les héros y sont au moins aussi nombreux que
     * les siens : se saigner soi-même pour un seul héros serait un contresens.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @return array{heros: \Illuminate\Support\Collection<int, EtatPersonnageQuete>, monstres: \Illuminate\Support\Collection<int, InstanceMonstre>, utilisable: bool}
     */
    private function figuresDuDrain(SortDread $sort, Quete $quete, InstanceMonstre $instance, Collection $cibles): array
    {
        $cases = $this->casesDeZone($sort, $quete, $instance, $cibles);
        $heros = ZonesDeSort::herosSur($cibles, $cases);
        $index = [];

        foreach ($cases as $c) {
            $index[$c['x'].':'.$c['y']] = true;
        }

        $monstres = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)->with('monstre')->get()
            ->filter(fn (InstanceMonstre $m) => $m->id !== $instance->id
                && $m->position_x !== null
                // Une de ses cases dans la zone suffit (même règle que `monstresDuSort()`).
                && collect($m->cases())->contains(fn (array $c) => isset($index[$c['x'].':'.$c['y']]))
                // « immune to all spell effects » (Guardian Effigy) : le drain ne la saigne pas.
                && ! $m->monstre->immuniseAuxSorts())
            ->values();

        return [
            'heros' => $heros,
            'monstres' => $monstres,
            'utilisable' => $heros->isNotEmpty() && $heros->count() >= $monstres->count(),
        ];
    }

    /**
     * *Leach Life* : « rolls 1 red die for each other figure in the same room or
     * corridor. If the roll is equal to or greater than a target's Mind Points,
     * they lose 1 Body Point and the Spellcaster recovers 1 Body Point. »
     *
     * « Mind Points » = la JAUGE (`pv_mind`), comme les jets de rupture depuis le
     * 2026-10-01 : un esprit entamé résiste moins, et un Mind à 0 est touché à
     * tout coup. Le d6 est BRUT (une « red die » du texte), pas une face de
     * combat.
     *
     * @param  Collection<int, EtatPersonnageQuete>  $cibles
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadDrain(
        Groupe $groupe,
        Quete $quete,
        InstanceMonstre $instance,
        SortDread $sort,
        Collection $cibles,
        array $acteur,
    ): array {
        $figures = $this->figuresDuDrain($sort, $quete, $instance, $cibles);

        if ($figures['heros']->isEmpty() && $figures['monstres']->isEmpty()) {
            return $this->sortDreadGenericJournal($groupe, $sort, $acteur);
        }

        $regle = (array) data_get($sort->effet, 'drain', []);
        $perte = max(1, (int) ($regle['pv_perdus'] ?? 1));
        $gain = max(0, (int) ($regle['pv_rendus'] ?? 1));
        $resultats = [];
        $collateraux = [];
        $rendus = 0;

        foreach ($figures['heros'] as $cible) {
            $personnage = $cible->personnage;
            $de = $this->des->d6();
            $entree = ['cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom], 'de' => $de];

            if ($de < (int) $personnage->pv_mind) {
                $resultats[] = $entree + ['touche' => false, 'degats' => 0, 'pv_body_apres' => (int) $personnage->pv_body];

                continue;
            }

            if ($this->sorts->annuleProchainSortDegats($personnage)) {
                $resultats[] = $entree + ['touche' => true, 'absorbe' => true, 'degats' => 0];

                continue;
            }

            $subis = $this->degats->infligerAHeros(
                $personnage, $perte, MoteurDegats::SOURCE_SORT_DREAD,
                ['sort' => $sort->nom, 'lanceur_id' => (int) $instance->id],
            );
            $this->sorts->reveillerHeros($personnage);

            if ((int) $personnage->pv_body === 0 && $subis > 0) {
                $cible->update(['tombe' => true]);
            }

            if ($subis > 0) {
                $rendus += $gain;
            }

            $resultats[] = $entree + [
                'touche' => true,
                'degats' => $subis,
                'pv_body_apres' => (int) $personnage->pv_body,
                'cible_tombee' => (int) $personnage->pv_body === 0 && $subis > 0,
            ];
        }

        foreach ($figures['monstres'] as $monstre) {
            $de = $this->des->d6();

            if ($de < (int) $monstre->pv_mind) {
                $collateraux[] = ['monstre' => $monstre->nomAffiche(), 'de' => $de, 'touche' => false, 'degats' => 0];

                continue;
            }

            $coup = $this->blesserMonstre($monstre, $perte, null);

            if ($coup['degats'] > 0) {
                $rendus += $gain;
            }

            $collateraux[] = $coup + ['monstre' => $monstre->nomAffiche(), 'de' => $de, 'touche' => true];
        }

        $avant = (int) $instance->pv_body;
        $apres = min($instance->pvBodyMax(), $avant + $rendus);
        $instance->update(['pv_body' => $apres]);

        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'resultats' => $resultats,
            'drain' => ['pv_rendus' => $apres - $avant, 'pv_body_apres' => $apres],
        ];

        if ($collateraux !== []) {
            $payload['monstres_touches'] = $collateraux;
        }

        Journal::ajouter($groupe, 'combat', $payload, $acteur);

        return $payload;
    }

    /**
     * *Beseech Dread Powers!* — « The spellcaster may immediately cast this spell
     * in response to being reduced to 0 body points. Roll 1 red die. 1-2 Ignored.
     * 3-5 Place a Gargoyle in the spellcaster's space. 6 The air chills. Each
     * hero in the same room or corridor loses 2 body points. »
     *
     * Appelé par `MoteurDegats::infligerAMonstre()` au moment où le coup achève le
     * lanceur — le même point de passage que *Raise the Dead*. Sans action : le
     * moteur la lance dès qu'elle est encore en main (ni oubliée, ni déjà
     * lancée). Le Sorcier tombe quoi qu'il arrive (la carte ne le sauve pas) ; la
     * Gargouille naît sur SA case, devenue libre.
     *
     * @return array<string, mixed>|null
     */
    public function reactionALaChute(InstanceMonstre $sorcier): ?array
    {
        $quete = $sorcier->quete;
        $groupe = $quete?->groupe;

        if ($quete === null || $groupe === null || $sorcier->position_x === null
            || ! $this->aCapacite($sorcier, 'sorts_uniques')) {
            return null;
        }

        $sort = $this->sortsDisponiblesTous($sorcier, $quete)
            ->first(fn (SortDread $s) => $s->type === Mot::TYPE_REACTION
                && data_get($s->effet, 'reaction') === 'zero_pv_du_lanceur');

        if ($sort === null) {
            return null;
        }

        $this->consommerUsage($sorcier, $quete, $sort);

        $de = $this->des->d6();
        $ligne = [];

        foreach ((array) data_get($sort->effet, 'sur_zero_pv', []) as $candidate) {
            $ligne = (array) $candidate;

            if ($de <= (int) ($ligne['jusqu_a'] ?? 6)) {
                break;
            }
        }

        $issue = (string) ($ligne['issue'] ?? 'ignoree');
        $payload = [
            'type' => 'sort_dread',
            'sort' => $sort->nom,
            'reaction' => 'zero_pv_du_lanceur',
            'sans_action' => true,
            'de' => $de,
            'issue' => $issue,
        ];

        if ($issue === 'invoque') {
            $invoques = [];

            foreach ((array) ($ligne['invoque'] ?? []) as $nom => $nombre) {
                $catalogue = Monstre::query()->where('nom_base', $nom)->orderBy('id')->first();

                for ($n = 0; $catalogue !== null && $n < (int) $nombre; $n++) {
                    $nouveau = InstanceMonstre::create([
                        'quete_id' => $quete->id,
                        'monstre_id' => $catalogue->id,
                        'pv_body' => $catalogue->pv_body,
                        'pv_mind' => $catalogue->pv_mind,
                        'position_x' => $sorcier->position_x,
                        'position_y' => $sorcier->position_y,
                        'etat' => 'actif',
                    ]);
                    $this->reinitialiserUsagesInstance($nouveau->setRelation('monstre', $catalogue), $quete);
                    $invoques[] = [
                        'monstre' => $nouveau->nomAffiche(),
                        'x' => (int) $sorcier->position_x,
                        'y' => (int) $sorcier->position_y,
                        'instance_id' => (int) $nouveau->id,
                    ];
                }
            }

            $payload['invoques'] = $invoques;
        }

        if ($issue === 'froid') {
            $debout = $quete->etatsPersonnages()->where('tombe', false)->with('personnage')->get();
            $perte = max(1, (int) ($ligne['pv_perdus'] ?? 2));
            $resultats = [];

            foreach (ZonesDeSort::herosSur($debout, $this->casesDeZone($sort, $quete, $sorcier, $debout)) as $cible) {
                $personnage = $cible->personnage;
                $subis = $this->degats->infligerAHeros(
                    $personnage, $perte, MoteurDegats::SOURCE_SORT_DREAD,
                    ['sort' => $sort->nom, 'lanceur_id' => (int) $sorcier->id],
                );

                if ((int) $personnage->pv_body === 0 && $subis > 0) {
                    $cible->update(['tombe' => true]);
                }

                $resultats[] = [
                    'cible' => ['personnage_id' => $personnage->id, 'nom' => $personnage->nom],
                    'degats' => $subis,
                    'pv_body_apres' => (int) $personnage->pv_body,
                    'cible_tombee' => (int) $personnage->pv_body === 0 && $subis > 0,
                ];
            }

            $payload['resultats'] = $resultats;
        }

        Journal::ajouter($groupe, 'combat', $payload, [
            'type' => 'monstre', 'id' => $sorcier->id, 'nom' => $sorcier->nomAffiche(),
        ]);

        return $payload;
    }

    /**
     * « Until the start of the spellcaster's next turn » : le bouclier posé par
     * CE lanceur tombe au début de son tour. Annoncé s'il tombait vraiment.
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>|null
     */
    private function expirerBuffsAuTourDuLanceur(Groupe $groupe, Quete $quete, InstanceMonstre $lanceur, array $acteur): ?array
    {
        $noms = [];

        foreach ($quete->instancesMonstres()->where('etat', 'actif')->get() as $m) {
            $buff = $m->etatDread('buff_defense');

            if (is_array($buff) && (int) ($buff['par'] ?? 0) === (int) $lanceur->id) {
                $m->poserEtatDread('buff_defense', null);
                $noms[] = $m->nomAffiche();
            }
        }

        if ($noms === []) {
            return null;
        }

        $payload = [
            'type' => 'effet_dread',
            'mecanique' => 'buff_faction',
            'texte' => 'Le bouclier de protection se dissipe ('.implode(', ', $noms).')',
            'ton' => 'info',
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }

    /**
     * Ouverture d'un nouveau round : « this turn only » (*Sharpen Blades*) tombe
     * pour tous ; un bouclier dont le lanceur n'est plus debout tombe aussi (il
     * n'aura jamais de « prochain tour »). Rend les annonces à publier.
     *
     * @return list<array<string, mixed>>
     */
    public function expirerBuffsDeRound(Groupe $groupe, Quete $quete): array
    {
        $annonces = [];
        $lames = [];
        $boucliers = [];

        foreach ($quete->instancesMonstres()->where('etat', 'actif')->get() as $m) {
            if ($m->etatDread('buff_attaque') !== null) {
                $m->poserEtatDread('buff_attaque', null);
                $lames[] = $m->nomAffiche();
            }

            $buff = $m->etatDread('buff_defense');

            if (is_array($buff)
                && ! $quete->instancesMonstres()->whereKey((int) ($buff['par'] ?? 0))->where('etat', 'actif')->exists()) {
                $m->poserEtatDread('buff_defense', null);
                $boucliers[] = $m->nomAffiche();
            }
        }

        foreach ([
            ['Les lames aiguisées s\'émoussent', $lames],
            ['Le bouclier de protection se dissipe (son lanceur est tombé)', $boucliers],
        ] as [$texte, $noms]) {
            if ($noms === []) {
                continue;
            }

            $payload = ['type' => 'effet_dread', 'mecanique' => 'buff_faction', 'texte' => $texte.' — '.implode(', ', $noms), 'ton' => 'info'];
            Journal::ajouter($groupe, 'action', $payload);
            $annonces[] = $payload;
        }

        return $annonces;
    }

    /**
     * Libellés publiés (conditions d'un monstre, `EtatGroupe`) des états de sort
     * que porte une créature — un effet automatique que rien n'annonce est
     * injouable : la table doit voir le Marteau, les jetons, le bouclier.
     *
     * @return list<string>
     */
    public static function etiquettesDread(InstanceMonstre $m): array
    {
        $e = [];

        if (($j = (int) $m->etatDread('jetons_ombre', 0)) > 0) {
            $e[] = "Parchemins de Morcar ({$j} jeton".($j > 1 ? 's' : '').')';
        }

        if (($b = (int) $m->etatDread('bonus_attaque', 0)) > 0) {
            $e[] = "Marteau de la Ruine (+{$b} dés d'attaque)";
        }

        if ((int) data_get($m->etatDread('buff_defense'), 'des', 0) > 0) {
            $e[] = 'Bouclier de protection (+'.(int) data_get($m->etatDread('buff_defense'), 'des', 0).' dé de défense)';
        }

        if ((int) data_get($m->etatDread('buff_attaque'), 'des', 0) > 0) {
            $e[] = 'Lames aiguisées (+'.(int) data_get($m->etatDread('buff_attaque'), 'des', 0).' dé d\'attaque)';
        }

        return $e;
    }

    /**
     * Journal générique si aucune cible pertinente (sort non lancé, raison log).
     *
     * @param  array<string, mixed>  $acteur
     * @return array<string, mixed>
     */
    private function sortDreadGenericJournal(Groupe $groupe, SortDread $sort, array $acteur): array
    {
        $payload = [
            'type' => 'sort_dread_annule',
            'sort' => $sort->nom,
            'raison' => 'aucune_cible',
        ];
        Journal::ajouter($groupe, 'action', $payload, $acteur);

        return $payload;
    }
}
