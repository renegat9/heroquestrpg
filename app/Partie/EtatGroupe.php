<?php

declare(strict_types=1);

namespace App\Partie;

use App\Engine\MotsClesTerrain;
use App\Events\EtapePreparation;
use App\Http\Controllers\Api\TableController;
use App\Models\Carte;
use App\Models\Condition;
use App\Models\Epreuve;
use App\Models\EtatPersonnageQuete;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\GroupeMercenaire;
use App\Models\InstanceMonstre;
use App\Models\Mobilier;
use App\Models\Personnage;
use App\Models\Piege;
use App\Models\Quete;
use App\Models\Terrain;
use App\Partie\Images\BibliothequeImages;
use App\Partie\Narration\BibliothequeNarration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;

/**
 * Construit le payload « EtatGroupe » du contrat (docs/contrat-api.md) —
 * réutilisé par GET /api/groupes/{identifiant}/etat ET par le broadcast
 * `.groupe.etat` (EtatGroupeDiffuse) : une seule source de forme.
 *
 * En phase hub : quete/carte sont null, entites/initiative vides.
 */
final class EtatGroupe
{
    public function __construct(private readonly MoteurSorts $sorts) {}

    /** Clé du cache de l'indicateur « MJ réfléchit » (écrite par MjReflechit). */
    public static function cleMjReflechit(int $groupeId): string
    {
        return "partie:mj_reflechit:{$groupeId}";
    }

    /**
     * LE ROSTER DU HUB — les héros actifs dans l'ordre du tour, avec leur statut « prêt ». UN seul constructeur pour
     * `groupe.prets` (`GET /etat`), `.prets.maj` (`POST /pret`) et la réponse de `PUT /ordre` : il y en avait trois
     * copies, et la troisième aurait oublié le pilote.
     *
     * - `nom` : sinon la manette d'un coéquipier affichait « Perso n°59 », faute de roster partagé.
     * - `pilote_joueur_id` et `classe` (lot M2) : au hub, `entites` est vide ; c'est donc ICI que la manette lit quels
     *   héros elle pilote (bandeau de héros, « prêt » pour chacun). Le pilote est RÉSOLU (`Groupe::piloteDuPivot()`),
     *   jamais `null`.
     * - `proprietaire_joueur_id` et `confie` (reste du lot M2) : la manette du PROPRIÉTAIRE affiche « Confier » ou
     *   « Confié à … » sur CE roster — `confie` est décidé ici (pilote résolu ≠ propriétaire), jamais re-comparé à l'écran.
     *
     * @return list<array{personnage_id: int, nom: string, classe: string, pilote_joueur_id: int, proprietaire_joueur_id: int, confie: bool, bourse: int|null, pret: bool}>
     */
    public static function prets(Groupe $groupe): array
    {
        $prets = Cache::get("partie:pret:{$groupe->id}", []);
        $bourseParHeros = app(Bourses::class)->parHeros($groupe);

        return $groupe->personnages()
            ->wherePivot('actif', true)
            ->orderBy('groupe_personnages.ordre_initiative') // roster affiché dans l'ordre du tour
            ->get(['personnages.id', 'personnages.nom', 'personnages.classe', 'personnages.joueur_id', 'personnages.or'])
            ->map(function ($p) use ($prets, $bourseParHeros) {
                $pilote = Groupe::piloteDuPivot($p);
                $proprietaire = (int) $p->joueur_id;

                return [
                    'personnage_id' => (int) $p->id,
                    'nom' => $p->nom,
                    'classe' => $p->classe,
                    'pilote_joueur_id' => $pilote,
                    'proprietaire_joueur_id' => $proprietaire,
                    'confie' => $pilote !== $proprietaire,
                    // MODE CLASSIQUE : la bourse de CE héros (`Bourses`) ; `null` quand le groupe tient un pot commun
                    // (`groupe.or`). L'écran lit ce `null`, il ne re-dérive pas le mode.
                    'bourse' => $bourseParHeros ? (int) $p->or : null,
                    'pret' => (bool) ($prets[$p->id] ?? false),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(Groupe $groupe): array
    {
        $queteCourante = $groupe->phase === 'quete' ? $groupe->queteCourante : null;
        $quete = $queteCourante;

        // TPK (doc 05 §6, contrat) : au hub, la dernière quête ÉCHOUÉE reste
        // exposée (carte/entités comprises) tant qu'elle n'est ni reprise ni
        // remplacée — le bandeau « recharger / abandonner » de la table et
        // l'écran d'attente de la manette testent quete.etat === 'echouee'.
        // (L'ambiance sonore, elle, reste calculée sur la quête COURANTE :
        // sceneAmbiance rend 'defaite' au hub après un échec, pas 'boss'.)
        if ($quete === null && $groupe->phase === 'hub') {
            $derniere = $groupe->quetes()->orderByDesc('position_arc')->first();
            if ($derniere !== null && $derniere->etat === 'echouee') {
                $quete = $derniere;
            }
        }

        $narrateurActif = TableController::narrateurActif($groupe);
        // ⚠ Un groupe porte DEUX thèmes distincts (René, 2026-09-24), et
        // aucun des deux n'était publié : le narrateur ne voyait ni le thème
        // NARRATIF saisi à la création, ni la boîte de BESTIAIRE qui pilote
        // réellement ce qui peuple le donjon. `themeBestiaireDuGroupe()` est
        // le point de passage UNIQUE — jamais `theme_bestiaire` brut, qui vaut
        // `null` sur une campagne antérieure à cette colonne — et le libellé
        // est déjà DÉCIDÉ ici : le client ne traduit jamais un identifiant de
        // boîte (`DemarreurQuete::LIBELLES_BOITES`, seule source du texte).
        // Bestiaire AUTO ou MANUEL (2026-09-28) : `BestiaireGroupe`, point de
        // passage unique — le libellé en sort déjà rédigé.
        $bestiaire = BestiaireGroupe::duGroupe($groupe);
        // Ni un combat d'arène ni un groupe classique n'ont de bestiaire de campagne : rien de la rotation des boîtes
        // n'est publié pour eux.
        $sansBestiaire = $groupe->estArene() || $groupe->estClassique();
        $preambuleGroupe = [
            'id' => $groupe->id,
            'identifiant' => $groupe->identifiant,
            'nom' => $groupe->nom,
            'phase' => $groupe->phase,
            // MODE ARÈNE (lot A5) : `campagne` ou `arene` — les écrans affichent le salon au lieu du hub de campagne.
            'mode' => $groupe->mode ?? Groupe::MODE_CAMPAGNE,
            // Lot H1 : `story` ou `heroic` — en Heroic, un héros à terre prend un crâne, puis meurt.
            'mode_mort' => $groupe->mode_mort ?? Groupe::MORT_STORY,
            // LA RÉPUTATION (mode classique, lot K6) : les jetons du groupe, au hub comme en quête (une offre s'y paie) —
            // clé d'un groupe classique seulement.
            ...($groupe->estClassique() ? ['reputation' => (int) $groupe->jetons_reputation] : []),
            'or' => (int) $groupe->or,
            'etat' => $groupe->etat,
            'narrateur_actif' => $narrateurActif,
            // Thème NARRATIF libre, saisi à la création (« crypte »…) — texte
            // déjà humain, jamais un identifiant à traduire ; `null` tant
            // qu'aucun n'a été donné.
            'theme' => $groupe->theme,
            // Boîte de BESTIAIRE, FIGÉE pour toute la campagne — l'identifiant
            // ET son libellé lisible, les deux décidés ici, jamais par le
            // client.
            // `null` hors rotation historique : la liste (cochée, choisie par le
            // MJ, tirée) est dans `bestiaire_boites`.
            // MODE ARÈNE : pas de bestiaire de campagne — le Defender est composé au salon (`groupe.arene`). Rien de
            // la rotation des boîtes n'est publié, sans quoi la table affichait une boîte tirée pour rien.
            // MODE CLASSIQUE (vu à l'écran le 2026-11-14) : pas de bestiaire de campagne non plus — les monstres sont ceux
            // que l'auteur a posés. La table affichait « First Light » à côté d'une campagne construite.
            'theme_bestiaire' => $sansBestiaire || $bestiaire->estFiltre() ? null : ($bestiaire->boites[0] ?? null),
            'theme_bestiaire_libelle' => $sansBestiaire ? null : $bestiaire->libelle(),
            'bestiaire_mode' => $sansBestiaire ? null : $bestiaire->mode,
            'bestiaire_boites' => $sansBestiaire ? [] : $bestiaire->boites,
            // Scène sonore courante (boucle d'ambiance jouée par la table).
            'ambiance' => $this->sceneAmbiance($groupe, $queteCourante),
            // Illustration du lieu de repos (hub) — générée en arrière-plan
            // (null tant qu'absente → la table affiche le fond par défaut).
            'image_url' => app(BibliothequeImages::class)->urlDynOuVignette('hub', $groupe->id),
        ];

        // MODE ARÈNE (lot A5) : le SALON remplace le hub de campagne — aucun marché, recrutement, compagnon, faveur ni
        // prologue n'existe en arène, et rien n'en est publié. `GroupesArene::publier()` décide tout.
        if ($groupe->estArene()) {
            // A9a : un Monster vs Monster publie SON salon (camps, puissance convenue, tirage, sélection alternée).
            $preambuleGroupe['arene'] = $groupe->estMonstresContreMonstres()
                ? app(\App\Partie\Arene\MonstresContreMonstres::class)->publier($groupe)
                : ['variante' => Groupe::VARIANTE_COOP, ...app(\App\Partie\Arene\GroupesArene::class)->publier($groupe)];
        }

        // En phase hub : expose les statuts « prêt » des personnages actifs.
        if ($groupe->phase === 'hub' && ! $groupe->estArene()) {
            $preambuleGroupe['prets'] = self::prets($groupe);

            // Reste du lot M2 : à qui un héros de ce groupe peut être CONFIÉ — la règle même de `PUT /pilote`
            // (`PilotageHeros::pilotesPossibles()`), décidée ici : l'écran ne re-dérive pas l'appartenance.
            // Mode CLASSIQUE seulement (René, 2026-11-17) : un groupe RPG ne publie pas cette liste — on n'y confie pas
            // de héros, pour le moment.
            if ($groupe->estClassique()) {
                $preambuleGroupe['pilotes_possibles'] = app(PilotageHeros::class)->pilotesPossibles($groupe)
                    ->map(fn (\App\Models\Joueur $j) => ['joueur_id' => (int) $j->id, 'pseudo' => (string) $j->pseudo])
                    ->values()
                    ->all();
            }

            // Alliés recrutés (3.5) exposés au hub : la carte étant absente, les
            // recrues ne sont pas dans `entites` (filtrées sur position) — ce bloc
            // permet à la manette (panneau de recrutement) ET à la table d'afficher
            // les alliés déjà embauchés, et met à jour la liste en direct après un
            // recrutement (EtatGroupeDiffuse). Sert aussi au front à savoir qu'un
            // compagnon animal est déjà pris (un seul par groupe).
            $preambuleGroupe['mercenaires'] = $this->mercenairesRecrutes($groupe);

            // COMPAGNON ANIMAL OFFERT (Against the Ogre Horde p. 8-9, « at no cost ») : la
            // proposition, DÉCIDÉE côté serveur (`CompagnonOffert`) — le seuil de quatre héros,
            // « une seule fois » et la liste des animaux n'ont pas à être re-dérivés par un
            // écran. `null` quand il n'y a rien à proposer (déjà tranché, quête lancée, ou
            // quatre héros) ; sinon `{nb_heros, seuil, consigne, animaux}`, la liste étant la
            // LISTE BLANCHE que `POST …/compagnon-offert` revalide.
            $preambuleGroupe['compagnon_offert'] = app(CompagnonOffert::class)->publier($groupe);

            // STATUT DE GARDIEN (chantier 1c, Wizards of Morcar, 2026-10-06) :
            // la DÉCISION publiée côté serveur — le panneau de recrutement
            // affiche un message de blocage plutôt que de recalculer la
            // condition (2 quêtes achevées) côté client.
            $preambuleGroupe['gardien'] = $groupe->estGardien();

            // DÉPART DE LA QUÊTE (fin de campagne, 2026-10-16) : la décision de
            // `DemarreurQuete::refusDeDepart()`, le même point de passage que `POST /pret` et
            // `POST /quetes`. Campagne GAGNÉE : « Prêt » (manette) et « Lancer la quête » (table)
            // se masquent, et le motif écrit ici s'affiche à leur place — aucun écran ne redérive la victoire.
            $motifDepart = app(DemarreurQuete::class)->refusDeDepart($groupe);
            $preambuleGroupe['depart_possible'] = $motifDepart === null;
            $preambuleGroupe['depart_motif'] = $motifDepart;

            // MARCHÉ FERMÉ avant la prochaine quête (lot K5c, R8) : la décision de `PhaseMarche::motifFermeture()`, la
            // même que la route — la table masque « Ouvrir le marché » sur ce booléen.
            // CLÔTURE offerte ou non (vu à l'écran le 2026-11-16) : la table proposait « Clôturer » à un groupe classique,
            // à qui `EtapesCampagne::CLASSIQUE` la ferme. La décision du registre des étapes, publiée telle quelle.
            // ⚠ Les deux clés ne sont publiées que pour un groupe CLASSIQUE : la branche `mode-classique` ne change rien au
            // payload d'un groupe RPG ni d'arène (René, 2026-11-17) — sans clé, la table garde son affichage d'avant.
            if ($groupe->estClassique()) {
                // Un marché fermé s'ouvre quand même, restreint, si le groupe a un jeton de réputation à échanger (K6).
                $accesMarche = app(\App\Partie\Marche\PhaseMarche::class)->accesAuHub($groupe);
                $preambuleGroupe['marche_ouvert'] = $accesMarche['ouvert'];
                $preambuleGroupe['marche_motif'] = $accesMarche['motif'];
                $preambuleGroupe['cloture_ouverte'] = $groupe->etapeOuverte(\App\Partie\Arene\EtapesCampagne::CLOTURE);
            }

            // MODE CLASSIQUE (fin du lot S1) : la campagne, la quête qui vient, et si le CHOIX de campagne est ouvert —
            // décidé par `ChoixCampagne`, la manette n'affiche « Choisir une campagne » que sur `choix_ouvert`.
            if ($groupe->estClassique()) {
                $preambuleGroupe['classique'] = app(\App\Partie\Classique\ChoixCampagne::class)->resumeHub($groupe);
            }

            // DÉCISIONS de recrutement, héros par héros (prix réel avec la Potion
            // de charme, recrutable ou non, et le motif) : `RecrutementHub` est
            // le seul point de passage. La manette affiche la ligne de son héros
            // sans rien recalculer — l'ancien contrôle « or < prix catalogue »
            // grisait un recrutement que le serveur aurait accepté.
            // ⚠ Seulement si le recrutement est OUVERT à ce groupe (`EtapesCampagne`, par `Groupe::etapeOuverte()`). Vu à
            // l'écran le 2026-11-14 : la manette d'un groupe CLASSIQUE affichait le panneau « Recruter un allié », sa
            // « bourse commune » et le motif « deux quêtes achevées », alors que le recrutement lui est fermé — un
            // écran qui offre ce que le serveur refusera. La décision est publiée : la manette ne teste pas le mode.
            // DON D'OR (mode classique, bourse par héros) : offert ou non, DÉCIDÉ ici — la même garde que la route
            // (`Bourses::donOuvert()`). La manette n'affiche « Donner de l'or » que sur ce booléen.
            $preambuleGroupe['don_or_ouvert'] = app(Bourses::class)->donOuvert($groupe);

            $recrutementOuvert = $groupe->etapeOuverte(\App\Partie\Arene\EtapesCampagne::MERCENAIRES)
                // MODE CLASSIQUE (lot K6) : ouvert seulement si la campagne offre des mercenaires.
                && (! $groupe->estClassique() || app(\App\Partie\Classique\MercenairesCampagne::class)->ouvert($groupe));
            $preambuleGroupe['recrutement_ouvert'] = $recrutementOuvert;
            $preambuleGroupe['recrutement'] = $recrutementOuvert ? app(RecrutementHub::class)->publier($groupe) : null;

            // Annonces de FIN DE QUÊTE (entretien, faveur de Hopekins Rest,
            // Peacekeeper) : lues depuis le journal, jamais recalculées — un effet
            // automatique que rien n'annonce est injouable. Bornées à la DERNIÈRE
            // quête achevée.
            $derniereQuete = $groupe->quetes()->where('etat', 'terminee')->orderByDesc('id')->value('id');
            $preambuleGroupe['mercenaires_entretien'] = $this->annonceDeQuete($groupe, 'mercenaire_entretien', $derniereQuete);
            $preambuleGroupe['faveur_hopekins'] = $this->annonceDeQuete($groupe, 'faveur_hopekins', $derniereQuete);
            // FAVEURS DE HOPEKINS REST, tour de hub (Wizards of Morcar, René 2026-10-16) : ce que chaque
            // héros a choisi à ce tour (lieu, ou aucun, avec ce que la faveur a fait) et qui doit encore
            // choisir. Décidé ici, jamais recalculé par la table ni la manette. `null` hors tour.
            $preambuleGroupe['hopekins'] = $this->hopekinsHub($groupe);
            $preambuleGroupe['peacekeeper'] = $this->annonceDeQuete($groupe, 'peacekeeper_quete', $derniereQuete);
            // Brassards éveillés par la quête qui vient de finir (Fangwarden Armlet).
            $preambuleGroupe['objets_reveilles'] = $this->annonceDeQuete($groupe, 'objets_reveilles', $derniereQuete);
            // Le vote de SORTIE qui vient de ramener le groupe au hub : le fil de la quête est
            // vidé dès le retour, la résolution du vote doit rester lisible ici.
            $voteSortie = $this->annonceDeQuete($groupe, 'vote_sortie_resolu', $derniereQuete);
            $preambuleGroupe['vote_sortie'] = ($voteSortie['applique'] ?? false) ? $voteSortie : null;

            // Prologue de campagne (prémisse + menace) : exposé au hub pour que
            // l'écran de table l'affiche/le relise — `auto` (true tant qu'aucune
            // quête n'a eu lieu) déclenche l'ouverture automatique au lancement.
            $premisse = data_get($groupe->plan_campagne, 'premisse');
            if (is_string($premisse) && $premisse !== '') {
                $preambuleGroupe['prologue'] = [
                    'texte' => $premisse,
                    'url' => app(BibliothequeNarration::class)->urlDynamiqueSiCache($premisse),
                    'menace' => data_get($groupe->plan_campagne, 'menace'),
                    'auto' => ! $groupe->quetes()->exists(),
                ];
            }
        }

        $derniereNarration = $this->derniereNarration($groupe);

        return [
            'groupe' => $preambuleGroupe,
            'quete' => $quete === null ? null : [
                'id' => $quete->id,
                'titre' => $quete->titre,
                // MODE ARÈNE (lot T4) : les cases de trophée encore couvertes (FACE CACHÉE, sans la tuile) et les deux
                // réserves d'équipe, tuile par tuile — `TropheesArene::publier()`. `null` hors de l'arène.
                'trophees' => app(\App\Partie\Arene\TropheesArene::class)->publier($quete),
                'position_arc' => $quete->position_arc,
                'type_jalon' => $quete->type_jalon,
                'etat' => $quete->etat,
                // Pourquoi le groupe est là. Le moteur lisait cet objectif
                // depuis toujours pour décider de la victoire, mais ne le
                // montrait à personne : en partie réelle, un groupe a exploré
                // huit salles sur dix en s'éloignant du boss qu'il devait
                // abattre. `null` quand le gabarit n'en déclare pas — la
                // manette n'affiche alors rien plutôt qu'une consigne creuse.
                'objectif' => $quete->objectif(),
                'objectif_libelle' => $quete->objectifLibelle(),
                // ⚠ ATTEINT ou non, et c'est la moitié qui manquait (René,
                // 2026-09-05 : « quand l'objectif est atteint, de
                // l'identifier »). Le libellé seul dit où aller, jamais si on
                // y est : le groupe repartait sans savoir s'il avait réussi —
                // et depuis que l'objectif majeur donne un niveau, c'est aussi
                // la seule chose qui dit si ce niveau est acquis.
                //
                // On publie le verdict du MOTEUR, celui-là même qui ouvre
                // `quitter_donjon` et déclenche la montée : deux réponses à la
                // même question dériveraient, et l'écran mentirait avec
                // l'autorité d'un écran. `null` sans objectif déclaré — on
                // n'annonce pas « accompli » là où rien n'était demandé.
                'objectif_accompli' => $quete->objectif() === null ? null : $quete->objectifAccompli(),
                // Cette quête-ci fait-elle monter d'un niveau ? Le troisième
                // déclencheur (doc 01 §5) porte sur les quêtes ORDINAIRES, où
                // rien ne le laissait deviner — un jalon, lui, s'annonce par
                // son boss.
                'objectif_majeur' => (bool) $quete->objectif_majeur,
                // SORTIE — qui manque à l'appel (René, 2026-10-10 : le vote de sortie ne
                // s'ouvre que si TOUS les héros debout sont dans la salle de départ).
                // Décision DÉJÀ prise par le serveur (`Quete::rassemblementDepart()`, la
                // même que celle du menu et du résolveur) : le client affiche `consigne`
                // et `absents`, il ne compare aucune position.
                'sortie' => $this->sortie($quete),
                // EFFETS GLOBAUX de la quête (Gruulob : « All Goblins in this quest… »),
                // figés au démarrage et publiés DÉCIDÉS (`texte` = la phrase affichée).
                // Tiennent jusqu'à la fin de la quête, même quand leur source tombe.
                // `[]` quand aucun monstre de la quête n'en porte : le bandeau ne s'affiche pas.
                'effets_globaux' => EffetsGlobauxQuete::publier($quete),
                // Illustration de scène de la quête (générée en arrière-plan).
                'image_url' => app(BibliothequeImages::class)->urlDynOuVignette('quete', $quete->id),
            ],
            'carte' => $this->carte($quete),
            'entites' => $quete === null ? [] : [
                ...$this->heros($groupe, $quete), ...$this->allies($groupe),
                ...$this->captifs($quete), ...$this->monstres($quete),
            ],
            'initiative' => $quete === null ? [] : $this->initiative($groupe, $quete),
            'narration' => $derniereNarration['texte'] ?? null,
            // Séquence de la dernière narration (Evenement.sequence) : sert au
            // client à ignorer une narration qui arriverait EN RETARD derrière
            // une plus récente déjà affichée (jobs asynchrones, ordre non garanti).
            'narration_sequence' => $derniereNarration['sequence'] ?? null,
            'mj_reflechit' => (bool) Cache::get(self::cleMjReflechit($groupe->id), false),
            // Étape de PRÉPARATION en cours (`null` = rien en route). Exposée
            // ici et pas seulement diffusée : un écran de table ouvert AU
            // MILIEU de la séquence — ou rechargé — doit retrouver où l'on en
            // est, sinon il attend devant un donjon muet sans savoir si
            // quelque chose se passe encore.
            'preparation' => Cache::get(EtapePreparation::cle($groupe->id)),
            // Fil du combat REJOUÉ depuis la base : le store ne le remplissait
            // qu'en direct (`.combat.journal`), si bien qu'un rafraîchissement
            // du téléphone — ou une session reprise, ou un joueur arrivé en
            // retard — repartait sur un fil vide. Pour un simple fil de texte
            // c'était un désagrément ; depuis qu'il porte l'HISTORIQUE DES JETS,
            // c'était perdre la seule trace consultable des dés.
            'journal_combat' => $quete === null ? [] : $this->journalCombat($groupe, $quete),
        ];
    }

    /**
     * Bloc `quete.sortie` : `{ouverte, type, lieu, cachee, verrouillee, verrou, salle_depart_requise, rassemble, absents[],
     * consigne, consigne_extraction}`. `ouverte` = la sortie est franchissable par le groupe sans jet ni clé (objectif
     * accompli, pas cachée, pas verrouillée — lot E4, remarque 1). `consigne` n'est renseignée que lorsque la sortie est
     * OUVERTE et que des héros debout n'ont pas rejoint la salle de départ (RPG) ; en classique, c'est la consigne de sortie.
     *
     * @return array{ouverte: bool, type: string|null, lieu: string|null, cachee: bool, verrouillee: bool, verrou: array{type: string, libelle: string}|null, salle_depart_requise: bool, rassemble: bool, absents: list<string>, consigne: string|null, consigne_extraction: string|null}
     */
    private function sortie(Quete $quete): array
    {
        $ouverte = $quete->sortieOuverte();

        // CE QUE LA SORTIE EST (lot E4, remarque 1, 2026-11-29). `type` et `lieu` disent PAR OÙ l'on quitte le donjon — jamais
        // « l'escalier » par défaut, quand la sortie est une porte. `cachee` : une sortie qui n'existe pas encore ne publie ni son
        // lieu ni son verrou (un verrou révélé trahirait la porte). `verrou` : pourquoi elle est fermée, décidé par
        // `VerrouDeSortie` ; `verrouillee` est là pour l'écran qui ne lit qu'un booléen.
        $sortieDuDonjon = $quete->sortieDuDonjon();
        $ayantSortie = $sortieDuDonjon['cases'] !== [] && ! $quete->sortieCachee();
        $verrou = $ayantSortie ? app(\App\Partie\Classique\VerrouDeSortie::class)->verrou($quete) : null;
        $decrit = [
            'ouverte' => $ouverte,
            'type' => $ayantSortie ? $sortieDuDonjon['type'] : null,
            'lieu' => $ayantSortie ? $quete->nomDeLaSortie() : null,
            'cachee' => $quete->sortieCachee(),
            'verrouillee' => $verrou !== null,
            'verrou' => $verrou === null ? null : ['type' => $verrou['type'], 'libelle' => \App\Partie\Classique\VerrouDeSortie::libelle($verrou)],
        ];

        // SORTIE CASE PAR CASE (mode classique) : ni rassemblement ni absents — chacun sort en personne, par une case de sortie.
        // La consigne est celle de `Quete::consigneDeSortie()`, publiée ici comme l'autre : aucun écran ne teste le mode.
        if ($quete->sortieEnPersonne()) {
            return [
                ...$decrit,
                'salle_depart_requise' => false,
                'rassemble' => true,
                'absents' => [],
                'consigne' => $quete->consigneDeSortie(),
                'consigne_extraction' => null,
            ];
        }

        $r = $quete->rassemblementDepart();

        return [
            ...$decrit,
            'salle_depart_requise' => $r['actif'],
            'rassemble' => $r['rassemble'],
            'absents' => array_column($r['absents'], 'nom'),
            'consigne' => $ouverte ? $quete->consigneRassemblement($r) : null,
            // Mission « secourir » : le captif doit être mené SUR l'escalier (pas seulement
            // dans la salle de départ — décision de René, 2026-10-10).
            'consigne_extraction' => $quete->consigneExtraction(),
        ];
    }

    /**
     * Les derniers jets/actions de la quête en cours, remis en lignes.
     *
     * On repasse par le MÊME formateur que la diffusion temps réel
     * (`JournalCombat`) plutôt que de reconstruire des lignes ici : deux
     * fabriques de lignes finiraient par diverger, et le client afficherait
     * un historique qui ne ressemble pas à ce qu'il a vu passer en direct.
     *
     * @return list<array<string, mixed>>
     */
    private function journalCombat(Groupe $groupe, Quete $quete): array
    {
        // ⚠ TOUS les types d'événement qui portent une action de jeu, pas seulement
        // `combat` (verdict Morcar 2026-10-09 §1) : un sort de soin, un levier, une
        // fouille ou le déplacement d'un monstre sont journalisés `action`/`jet`, et le
        // rejeu ne les voyait pas — les autres joueurs ne savaient pas ce qui arrivait
        // à leurs compagnons. `JournalCombat::TYPES_EVENEMENT` est la liste ; le
        // formateur décide (un type muet rend zéro ligne).
        // Fenêtre de 100 événements (et non 40) : la plupart des événements d'un
        // round (déplacements, attentes) ne rendent aucune ligne, et ils ne doivent
        // pas pousser hors de la fenêtre ceux qui en rendent.
        $evenements = Evenement::query()
            ->where('groupe_id', $groupe->id)
            ->where('quete_id', $quete->id)
            ->whereIn('type', JournalCombat::TYPES_EVENEMENT)
            ->orderByDesc('sequence')
            ->limit(100)
            ->get(['payload', 'acteur'])
            ->reverse();

        $entrees = [];

        foreach ($evenements as $evenement) {
            $payload = $evenement->payload;
            if (is_string($payload)) {
                $payload = json_decode($payload, true);
            }
            if (! is_array($payload)) {
                continue;
            }

            $acteur = $evenement->acteur;
            if (is_string($acteur)) {
                $acteur = json_decode($acteur, true);
            }

            $entrees[] = [$payload, (string) (data_get($acteur, 'nom') ?: 'Un héros')];
        }

        return array_slice(app(JournalCombat::class)->depuisEvenements($entrees), -24);
    }

    /**
     * Scène sonore courante, dérivée de l'état (pour la boucle d'ambiance de
     * la table). En quête : `boss` si un boss/sous-boss est actif, `combat`
     * s'il reste un monstre actif, sinon `exploration`. Au hub : `victoire`
     * après le boss final vaincu (fin de campagne), `defaite` après un TPK
     * (dernière quête échouée), sinon `hub`.
     */
    private function sceneAmbiance(Groupe $groupe, ?Quete $quete): string
    {
        if ($quete !== null) {
            // Seuls les monstres RÉVÉLÉS comptent pour l'ambiance (dormants = exploration).
            $actifs = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true);

            if ((clone $actifs)->whereHas('monstre', fn ($q) => $q->whereIn('tier', ['sous_boss', 'boss']))->exists()) {
                return 'boss';
            }

            return $actifs->exists() ? 'combat' : 'exploration';
        }

        $derniere = $groupe->quetes()->orderByDesc('position_arc')->first();

        if ($derniere !== null) {
            if ($derniere->etat === 'echouee') {
                return 'defaite';
            }
            if ($derniere->etat === 'terminee' && $derniere->type_jalon === 'boss_final') {
                return 'victoire';
            }
        }

        return 'hub';
    }

    /**
     * Carte jouable — cases + pièges CONNUS (détectés / désarmés /
     * déclenchés) + mobilier des salles DÉCOUVERTES + portes CONNUES : les
     * pièges encore cachés n'y figurent JAMAIS, la table ne doit pas les
     * montrer (contrat). Un passage secret non révélé, lui, ne figure PLUS du
     * tout dans `portes[]` (2026-09-11, remplace le déguisement `etat: 'mur'`
     * du 2026-09-10) : sa case d'EMBRASURE est peinte en ROCHE ci-dessous,
     * AVANT le brouillard — indiscernable de n'importe quel mur, sans plus
     * rien à publier pour le dire.
     *
     * @return array{largeur: int, hauteur: int, cases: list<list<string>>, pieges: list<array{x: int, y: int, etat: string, nom: string}>, mobilier: list<array{x: int, y: int, l: int, h: int, nom: string, bloque_mouvement: bool, bloque_vue: bool, pv_body: ?int, defense_dice: ?int, pv_restants: ?int}>, terrain: list<array{x: int, y: int, terrain_id: int, nom: string, cout_deplacement: int, bloque_mouvement: bool, bloque_vue: bool, paire_id: ?string}>, glace: list<array{x: int, y: int, cranes: int}>, portes: list<array{x: int, y: int, etat: string}>}|null
     */
    private function carte(?Quete $quete): ?array
    {
        $carte = $quete?->carte;

        if ($carte === null) {
            return null;
        }

        // ⚠ DEUX listes de portes, et il faut les deux — signalé en partie
        // réelle le 2026-09-04 : « on voit le couloir alors que le passage
        // secret n'est pas trouvé ».
        //
        //  - `$portes` est ce qu'on PUBLIE : `portes()` retire désormais
        //    ENTIÈREMENT toute porte secrète non révélée (2026-09-11) — sa
        //    case peinte en roche, quelques lignes plus bas, fait tout le
        //    travail qu'un déguisement `etat: 'mur'` faisait à la main ;
        //  - `$aretes` est ce qui BLOQUE LA VUE, et doit contenir la carte
        //    ENTIÈRE avec l'état BRUT (`secrete`, pas retiré). Une porte secrète
        //    non trouvée est la chose la plus opaque du donjon : c'est un mur,
        //    tant qu'on ne l'a pas percée.
        //
        // Les deux ne faisaient qu'une, et le brouillard recevait donc la liste
        // AMPUTÉE : l'arête ne portait plus de porte, le défaut
        // `?? 'ouverte'` la déclarait ouverte, et le flood-fill traversait le
        // passage secret comme un couloir ordinaire. Mesuré sur cinq donjons :
        // 12 à 16 cases inatteignables devenaient visibles — le couloir d'en
        // face, et la salle au bout.
        $portes = $this->portes($carte);
        // L'EMBUSCADE EN PORTE (mode classique, lot E2 — Morcar p. 4) : publiée comme une porte fermée ordinaire, rien ne la
        // trahit (`Classique\EmbuscadesClassiques::faussesPortes()`). Même filtre de brouillard que les vraies.
        foreach (\App\Partie\Classique\EmbuscadesClassiques::faussesPortes($quete) as $fausse) {
            $portes[] = [...$fausse, 'etat' => MoteurPortes::ETAT_FERMEE, 'embrasure' => null, 'arete' => true,
                'image_url' => app(BibliothequeImages::class)->urlPorte(MoteurPortes::ETAT_FERMEE), 'habillage' => null,
                'symbole_url' => app(BibliothequeImages::class)->urlSymbolePorte(MoteurPortes::ETAT_FERMEE, null, null),
                'symbole_rotation' => MoteurPortes::rotationSymbole($fausse)];
        }
        // Les cases CONNUES du groupe (brouillard + passage secret peint en roche) :
        // `casesConnues()`, point de passage unique — le déplacement du héros
        // la relit pour ne rien publier qui dépasse ce que cette carte montre.
        $cases = $this->casesConnues($quete);
        $decouvertes = $quete->sallesDecouvertes();

        // Ne pas trahir par-dessus le brouillard une porte totalement masquée :
        // on ne garde que celles dont AU MOINS une des deux cases reste visible
        // (sol non brouillé) — on voit alors la porte au bord de l'exploré.
        $portes = array_values(array_filter($portes, function (array $p) use ($cases) {
            [$a, $b] = Grille::casesPorte($p);

            return (($cases[$a['y']][$a['x']] ?? 'b') !== 'b') || (($cases[$b['y']][$b['x']] ?? 'b') !== 'b');
        }));

        return [
            'largeur' => (int) $carte->largeur,
            'hauteur' => (int) $carte->hauteur,
            'cases' => $cases,
            'pieges' => $this->pieges($carte),
            // Mobilier (doc 17) : contrairement aux pièges (cachés jusqu'à
            // détection), un meuble n'a rien à découvrir — sa seule condition
            // d'affichage est le même brouillard que le reste de la salle.
            'mobilier' => $this->mobilier($carte, $decouvertes, $cases),
            // ÉPREUVES (2026-08-24) : mêmes conditions d'affichage que le
            // mobilier — rien à découvrir, seulement le brouillard de la salle.
            // ⚠ On publie `tentee_par` : la table doit pouvoir montrer QUI a
            // déjà essayé, sinon le groupe renvoie deux fois le même héros sur
            // une épreuve qui ne lui répondra plus.
            // Rectangles des salles DÉCOUVERTES (2026-08-29), pour que la table
            // sache dire « ce qui est dans cette salle-ci ».
            // ⚠ Découvertes SEULEMENT : publier tous les rectangles révélerait
            // le nombre, la taille et la position des salles que le groupe n'a
            // pas ouvertes — `cases` est masqué par le brouillard, ceci le
            // contournerait par la porte de derrière.
            'salles' => collect($carte->grille['salles'] ?? [])
                ->filter(fn ($s, $i) => in_array((int) $i, $decouvertes, true))
                ->map(fn (array $s, $i) => [
                    'index' => (int) $i,
                    'x' => (int) $s['x'], 'y' => (int) $s['y'],
                    'largeur' => (int) $s['largeur'], 'hauteur' => (int) $s['hauteur'],
                    // La salle EN L d'un plateau construit (René, 2026-11-19) : ses rectangles de plus. Absente sinon.
                    ...(empty($s['parties']) ? [] : ['parties' => array_values((array) $s['parties'])]),
                ])
                ->values()
                ->all(),
            'epreuves' => $this->epreuves($carte, $decouvertes),
            // MODE ARÈNE (lot T4) : les cases de trophée encore couvertes, FACE CACHÉE (`[{x, y}]`, jamais la tuile) —
            // `TropheesArene::publier()`, le même point que `quete.trophees`. Vide hors de l'arène.
            'trophees' => app(\App\Partie\Arene\TropheesArene::class)->publier($quete)['cases'] ?? [],
            // ⚠ Les LEVIERS n'étaient publiés NULLE PART (corrigé 2026-08-27) :
            // aucun n'était donc dessiné. C'était sans conséquence tant qu'aucun
            // gabarit n'en posait ; ça ne l'est plus depuis qu'un levier demande
            // un jet de Body et peut commander l'unique porte d'une salle — un
            // mécanisme invisible qui verrouille le donjon.
            'leviers' => $this->leviers($carte, $cases),
            // TERRAIN (doc 18 §4, phase 4a) : cinquième couche, mêmes
            // conditions d'affichage que les leviers — une entrée ne porte pas
            // son index de salle (`{x, y, terrain_id}`, même format d'origine
            // que les leviers, cf. commentaire de `terrain()`), le brouillard
            // est le SEUL critère.
            'terrain' => $this->terrain($carte, $cases),
            // MUR DE GLACE (doc 18 §4) : couche DÉDIÉE `carte.grille['glace']`,
            // posée en cours de quête par le sort du boss — jamais le catalogue
            // `terrains`, jamais le mobilier. Publiée ici pour la même raison
            // que les leviers l'ont été le 2026-08-27 : elle bloquait le
            // mouvement côté moteur sans être dessinée nulle part.
            'glace' => $this->glace($carte, $cases),
            // DANGERS MOBILES AUTONOMES (2026-10-23) : rocher roulant et brume de la mort, couche `cartes.grille['dangers']`,
            // filtrée par le brouillard (`MoteurDanger::publier()`). Un danger en attente n'est jamais publié.
            // SYMBOLE DE LIVRET (2026-10-24) : le pictogramme du rocher ou de la brume TANT QU'IL ROULE (`urlSymboleDanger`).
            'dangers' => array_map(
                fn (array $danger) => [...$danger, 'symbole_url' => app(BibliothequeImages::class)->urlSymboleDanger($danger['nom'], $danger['etat'])],
                app(MoteurDanger::class)->publier($carte, $cases),
            ),
            // VOILE D'OMBRE (*Cloak of Shadows*, Wizards of Morcar, 2026-10-08) :
            // couche DÉDIÉE `carte.grille['ombre']`, posée en cours de quête par un
            // sort de héros. Un rectangle par voile avec son COMPTEUR de jetons
            // (« place 3 shadow tokens on this card ») : un voile qui s'amincit sans
            // qu'on le voie est un effet automatique muet. Même critère de
            // publication que la glace — le brouillard. `lanceur_id` n'est PAS
            // publié (l'entretien du sort n'est pas une information de jeu).
            'ombre' => app(MoteurOmbre::class)->publier($carte, $cases),
            // ESCALIER D'ENTRÉE (chantier escalier-entrée, 2026-10-05) : le
            // repère du plateau d'origine — toujours dans la salle de départ,
            // donc toujours visible en pratique, mais filtré par le MÊME
            // brouillard que les autres couches par pure CONSTANCE plutôt que
            // par nécessité. `null` sur une carte assemblée AVANT ce chantier.
            'escalier' => $this->escalier($carte, $cases),
            // ACCÈS d'une quête construite (mode classique, 2026-11-14) : les portes d'entrée et de sortie, et un
            // escalier de sortie distinct de l'entrée — ce que `escalier` ne montre pas déjà. Voir `acces()`.
            'acces' => $this->acces($quete, $cases),
            // LA CHARGE (lot K5k) : au sol, à sa case — la table la dessine. Quête à charge seulement (mode classique).
            ...(($charge = app(\App\Partie\Classique\Charge::class)->etat($quete)) !== null
                ? ['charge' => $charge['porteur_id'] === null && ! $charge['sortie'] ? ['nom' => $charge['nom'], 'x' => $charge['x'], 'y' => $charge['y']] : null]
                : []),
            // LA ZONE HORS DU PLATEAU (lot E2, G0052 q. 2 B) : sa case d'entrée et les figures qui y attendent. Quête à réserve seulement.
            ...(($reserve = app(\App\Partie\Classique\ReserveHorsPlateau::class)->etat($quete)) !== null ? ['reserve' => $reserve] : []),
            // LES MARQUEURS FOUILLABLES (lot E2, First Light q. 1) : les tuiles encore là, hors du brouillard.
            ...(($marqueurs = array_values(array_filter(\App\Partie\Classique\MarqueursFouillables::restants($quete),
                fn (array $c) => ($cases[$c['y']][$c['x']] ?? 'b') !== 'b'))) !== [] ? ['marqueurs' => $marqueurs] : []),
            // LE REPAIRE DES VOLEURS (lot E4, Frozen Horror q. 10 K) : les objets clés volés, reposés sur leur case, hors du brouillard.
            ...(($reposes = array_values(array_map(fn (array $o) => ['x' => $o['x'], 'y' => $o['y'], 'nom' => $o['nom']],
                array_filter(app(\App\Partie\Classique\RepaireDesVoleurs::class)->reposes($quete),
                    fn (array $o) => ($cases[$o['y']][$o['x']] ?? 'b') !== 'b')))) !== [] ? ['objets_reposes' => $reposes] : []),
            // LES MIROIRS (lot E4, Mage of the Mirror q. 9 B ; Dread Moon q. 7 G) : chaque bout d'un miroir de la quête, hors du
            // brouillard. `exige` : l'objet à porter pour le traverser ; `sens_unique` : on ne le traverse que dans un sens.
            ...(($miroirs = array_values(array_filter(\App\Partie\Classique\PassagesDUnPas::miroirs($quete),
                fn (array $m) => ($cases[$m['y']][$m['x']] ?? 'b') !== 'b'))) !== [] ? ['miroirs' => $miroirs] : []),
            // LE LABYRINTHE (lot E2, G1504 q. 7) : les tunnels numérotés, hors du brouillard. Quête à labyrinthe seulement.
            ...(($tunnels = array_values(array_filter(\App\Partie\Classique\Labyrinthe::tunnels($quete),
                fn (array $t) => ($cases[$t['y']][$t['x']] ?? 'b') !== 'b'))) !== [] ? ['tunnels' => $tunnels] : []),
            'portes' => $portes,
            // MURS EN ARÊTES : les murs que l'écran dessine en traits, sous le brouillard. Voir `murs()`.
            'murs' => $this->murs($carte, $cases),
        ];
    }

    /**
     * Les cases de la carte telles que le GROUPE les connaît : la grille réelle,
     * son passage secret non trouvé peint en roche, puis le brouillard de guerre
     * (`b` = inconnu). C'est EXACTEMENT ce que `carte()` publie sous `cases` —
     * extrait pour qu'une seconde lecture (les destinations de déplacement du
     * héros, `DeplacementHeros`) ne puisse jamais connaître une case que la carte
     * ne montre pas, ni en ignorer une qu'elle montre : « le serveur publie la
     * décision » ne doit pas devenir « le serveur publie plus que la carte ».
     *
     * @return list<list<string>>
     */
    public function casesConnues(Quete $quete): array
    {
        $carte = $quete->carte;

        if ($carte === null) {
            return [];
        }

        $aretes = (array) ($carte->grille['portes'] ?? []);
        $salles = (array) ($carte->grille['salles'] ?? []);
        // Une porte vit sur une ARÊTE (x,y,cote) — aucune case 'p' à poser —
        // mais bloque désormais AUSSI sa case d'EMBRASURE (René, 2026-09-11).
        $cases = $carte->grille['cases'] ?? [];

        // Passage secret NON TROUVÉ : sa case d'embrasure (`Grille::caseEmbrasure()`,
        // même règle que le moteur et que `portes()` ci-dessus) se peint en
        // ROCHE — AVANT le brouillard, pour qu'elle en suive exactement les
        // mêmes règles d'affichage (silhouette d'un mur qui borde une case
        // visible, mur qu'un héros touche…). C'est ce qui remplace le
        // déguisement `etat: 'mur'` posé le 2026-09-10 : la case fait le
        // travail, `portes()` n'a plus rien à publier pour ce cas (filtré
        // au-dessus).
        foreach ($aretes as $arete) {
            $etatArete = (string) ($arete['etat'] ?? 'ouverte');
            // Une porte SUR UNE ARÊTE n'a pas de case à peindre : non trouvée, son arête est publiée comme un MUR
            // (`murs()`), et rien ne la distingue du mur qui la prolonge.
            if ($etatArete === MoteurPortes::ETAT_SECRETE && ! ($arete['revele'] ?? false) && ! Grille::porteSurArete($arete)) {
                $embrasure = Grille::caseEmbrasure($arete, $salles);
                $cases[$embrasure['y']][$embrasure['x']] = 'm';
            }
        }

        // Brouillard de guerre (chantier 2) : on ne dévoile que les salles
        // découvertes et ce qu'on atteint depuis elles par des portes OUVERTES.
        // Lu EN BASE (§2.16) : la salle 0 (départ) est toujours incluse. Cet
        // avancement pilote le brouillard, donc les cases que la manette juge
        // accessibles — le perdre immobilisait tout le groupe.
        $decouvertes = $quete->sallesDecouvertes();
        // Positions des héros : un héros VOIT les murs qui le touchent. Sans
        // ça, un mur non adjacent à une zone déjà visible était renvoyé en `b`,
        // indiscernable d'un sol inconnu — la manette le proposait comme
        // destination et le serveur le refusait ensuite (tours perdus).
        $positionsHeros = $quete->etatsPersonnages()
            ->whereNotNull('position_x')
            ->get(['position_x', 'position_y'])
            ->map(fn ($e) => ['x' => (int) $e->position_x, 'y' => (int) $e->position_y])
            ->all();
        $cases = $this->appliquerBrouillard($cases, $salles, $decouvertes, $aretes, $positionsHeros, (array) ($carte->grille['murs'] ?? []),
            $quete->entreeEnCouloir(), app(\App\Partie\Classique\CouloirsVus::class)->vus($quete));

        return $cases;
    }

    /**
     * Brouillard de guerre : masque ('b') tout ce qui n'est pas encore vu — les
     * salles NON découvertes ET les couloirs derrière une porte fermée. Est
     * visible : les salles découvertes plus ce qu'on atteint depuis elles en
     * traversant des portes OUVERTES (une porte fermée bloque la vue au-delà) ;
     * l'intérieur d'une salle non découverte reste masqué même si sa porte est
     * ouverte (il faut y ENTRER pour la révéler — cf. decouvrirSalle). Purement
     * cosmétique : le moteur travaille toujours sur la carte réelle.
     *
     * @param  list<list<string>>  $cases
     * @param  list<array{x: int, y: int, largeur: int, hauteur: int}>  $salles
     * @param  list<int>  $decouvertes
     * @param  list<array{x: int, y: int, etat: string}>  $portes
     * @return list<list<string>>
     */
    private function appliquerBrouillard(array $cases, array $salles, array $decouvertes, array $portes, array $positionsHeros = [], array $murs = [], array $graines = [], ?array $couloirsVus = null): array
    {
        if ($salles === []) {
            return $cases; // pas de métadonnées de salle (vieille carte) : rien à masquer
        }

        $hauteur = count($cases);
        $largeur = $hauteur > 0 ? count($cases[0]) : 0;

        // État des portes indexé par ARÊTE canonique : une porte NON ouverte
        // coupe la vue sur sa cloison (on voit la porte, pas ce qu'il y a
        // derrière) ; ouverte, le regard passe.
        $porteArete = [];
        foreach ($portes as $porte) {
            [$a, $b] = Grille::casesPorte($porte);
            $porteArete[Grille::cleArete($a['x'], $a['y'], $b['x'], $b['y'])] = (string) ($porte['etat'] ?? 'ouverte');
        }
        // MURS EN ARÊTES : un mur ferme son arête au brouillard comme une porte close — sans quoi la vue fuirait d'une
        // salle vers le couloir qui la longe, à travers un mur qui n'occupe plus de case.
        foreach ($murs as $mur) {
            [$a, $b] = Grille::casesPorte($mur);
            $porteArete[Grille::cleArete($a['x'], $a['y'], $b['x'], $b['y'])] = 'mur';
        }
        $porteFermeeEntre = fn (int $x1, int $y1, int $x2, int $y2): bool => (($porteArete[Grille::cleArete($x1, $y1, $x2, $y2)] ?? 'ouverte') !== 'ouverte');

        $salleDe = fn (int $x, int $y): ?int => Salles::indexDe($salles, $x, $y);

        // Flood-fill des cases visibles depuis les salles découvertes, franchissant
        // les ARÊTES ouvertes (une porte fermée arrête la propagation).
        $visible = [];
        $file = [];

        foreach ($decouvertes as $i) {
            $s = $salles[$i] ?? null;
            if ($s === null) {
                continue;
            }
            foreach (Salles::cases($s) as ['x' => $x, 'y' => $y]) {
                if (($cases[$y][$x] ?? 'm') === 'm') {
                    continue; // mur intérieur : traité via le bord des cases visibles
                }
                if (! isset($visible["{$x},{$y}"])) {
                    $visible["{$x},{$y}"] = true;
                    $file[] = [$x, $y];
                }
            }
        }

        // …et depuis l'ENTRÉE EN COULOIR : une quête construite qui entre par une porte de couloir (René, 2026-11-16) n'a
        // aucune salle de départ — le couloir d'entrée en tient lieu, connu d'emblée comme l'est une salle de départ.
        // Sans cette graine, le groupe s'éveillerait dans le noir complet, sans une case où marcher. Seulement la case
        // de l'entrée, jamais « le couloir où se tient un héros » : ce serait changer le brouillard de toute partie (un
        // héros passé par la roche avec Traverser la Pierre verrait le couloir où il débouche).
        foreach ($graines as $h) {
            $x = (int) $h['x'];
            $y = (int) $h['y'];
            if ($salleDe($x, $y) !== null || ($cases[$y][$x] ?? 'm') === 'm' || isset($visible["{$x},{$y}"])) {
                continue;
            }
            $visible["{$x},{$y}"] = true;
            $file[] = [$x, $y];
        }

        // LE BROUILLARD DES COULOIRS (carte construite, 2026-11-17) : les cases de couloir VUES par un héros sont visibles,
        // elles seules — un couloir ne se dévoile plus en entier par la porte qu'on vient d'ouvrir. `null` (carte
        // générée, ou quête démarrée avant) : l'ancien brouillard, inchangé.
        foreach (array_keys($couloirsVus ?? []) as $cle) {
            if (! isset($visible[$cle])) {
                $visible[$cle] = true;
                [$cx, $cy] = array_map('intval', explode(',', (string) $cle));
                $file[] = [$cx, $cy];
            }
        }

        while ($file !== []) {
            [$x, $y] = array_pop($file);
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                $nx = $x + $dx;
                $ny = $y + $dy;
                if ($nx < 0 || $ny < 0 || $nx >= $largeur || $ny >= $hauteur) {
                    continue;
                }
                if (($cases[$ny][$nx] ?? 'm') === 'm' || isset($visible["{$nx},{$ny}"])) {
                    continue;
                }
                // Porte fermée sur l'arête franchie → on ne voit pas au-delà.
                if ($porteFermeeEntre($x, $y, $nx, $ny)) {
                    continue;
                }
                // L'intérieur d'une salle NON découverte reste masqué (il faut y ENTRER).
                $r = $salleDe($nx, $ny);
                if ($r !== null && ! in_array($r, $decouvertes, true)) {
                    continue;
                }
                // Un couloir que personne n'a VU reste masqué (carte construite, `$couloirsVus`).
                if ($r === null && $couloirsVus !== null && ! isset($couloirsVus["{$nx},{$ny}"])) {
                    continue;
                }
                $visible["{$nx},{$ny}"] = true;
                $file[] = [$nx, $ny];
            }
        }

        // Passe finale : tout ce qui n'est pas visible passe en brouillard, SAUF
        // un mur qui borde une case visible (silhouette des salles/couloirs vus).
        for ($y = 0; $y < $hauteur; $y++) {
            for ($x = 0; $x < $largeur; $x++) {
                if (isset($visible["{$x},{$y}"])) {
                    continue;
                }
                if (($cases[$y][$x] ?? 'm') === 'm') {
                    $borde = false;
                    foreach ([[1, 0], [-1, 0], [0, 1], [0, -1], [1, 1], [1, -1], [-1, 1], [-1, -1]] as [$dx, $dy]) {
                        if (isset($visible[($x + $dx).','.($y + $dy)])) {
                            $borde = true;
                            break;
                        }
                    }

                    // …ou un mur qu'un HÉROS touche : on voit les parois contre
                    // lesquelles on se tient, même dans une zone non révélée.
                    foreach ($positionsHeros as $h) {
                        if (abs($h['x'] - $x) <= 1 && abs($h['y'] - $y) <= 1) {
                            $borde = true;
                            break;
                        }
                    }
                    if (! $borde) {
                        $cases[$y][$x] = 'b';
                    }

                    continue;
                }
                $cases[$y][$x] = 'b';
            }
        }

        return $cases;
    }

    /**
     * Portes CONNUES de la carte (doc 14 §3.1/3.3). Le type de verrou d'une
     * porte verrouillée est exposé (icône cadenas côté table), ainsi que sa
     * case d'EMBRASURE (`embrasure: {x, y}`, `Grille::caseEmbrasure()`) — la
     * case que la porte bloque en plus de son arête (René, 2026-09-11), et
     * celle où `DungeonGrid.vue` centre désormais son battant. Publiée
     * plutôt que recalculée côté client : la manette tient son PROPRE
     * parcours (`DeplacementSheet.vue`) et devait déjà appliquer la même
     * règle pour ne jamais surbrillancer une case que le serveur refuse — un
     * second calcul de « quelle case est l'embrasure » aurait été une
     * deuxième copie de la règle, vouée à diverger dès qu'elle bouge.
     *
     * ⚠ Une porte SECRÈTE non révélée n'est **plus publiée du tout** ici
     * (2026-09-11 — remplace le déguisement `etat: 'mur'` du 2026-09-10) :
     * sa case d'embrasure est peinte en ROCHE (`carte()`, avant le
     * brouillard) exactement comme n'importe quel mur, donc il n'y a plus
     * rien à publier — la case fait tout le travail que le déguisement
     * faisait à la main. Voir `carte()` pour le détail.
     *
     * @return list<array{x: int, y: int, cote: string, etat: string, embrasure: array{x: int, y: int}, verrou?: string, image_url?: ?string, habillage: ?string, symbole_url: ?string, symbole_rotation: int}>
     */
    private function portes(Carte $carte): array
    {
        $salles = (array) ($carte->grille['salles'] ?? []);

        return collect($carte->grille['portes'] ?? [])
            ->filter(function (array $p) {
                $etatBrut = (string) ($p['etat'] ?? 'ouverte');

                return $etatBrut !== MoteurPortes::ETAT_SECRETE || ($p['revele'] ?? false);
            })
            ->map(function (array $p) use ($salles) {
                $etatBrut = (string) ($p['etat'] ?? 'ouverte');
                $porte = [
                    'x' => (int) $p['x'],
                    'y' => (int) $p['y'],
                    'cote' => (string) ($p['cote'] ?? 'e'), // arête EST ('e') ou SUD ('s')
                    'etat' => $etatBrut,
                    // Une porte SUR UNE ARÊTE (carte à murs en arêtes) n'a pas d'embrasure : `arete: true`, et l'écran la
                    // dessine sur le bord commun de ses deux cases. La décision est publiée, jamais déduite.
                    'embrasure' => Grille::porteSurArete($p) ? null : Grille::caseEmbrasure($p, $salles),
                    'arete' => Grille::porteSurArete($p),
                ];
                // ⚠ Une illustration PAR ÉTAT : c'est l'état qui porte
                // l'information, une image unique rendrait une porte close et
                // une porte dérobée indiscernables dans l'aperçu de salle.
                $porte['image_url'] = app(BibliothequeImages::class)->urlPorte($porte['etat']);

                if (isset($p['verrou']['type'])) {
                    $porte['verrou'] = (string) $p['verrou']['type'];
                }

                // MIROIR (Mage of the Mirror, 2026-10-29) : l'habillage décidé à l'assemblage et gardé par la carte
                // (`MoteurPortes::HABILLAGE_MIROIR`). Toujours présent, `null` pour une porte ordinaire.
                $porte['habillage'] = isset($p['habillage']) ? (string) $p['habillage'] : null;

                // SYMBOLE DE LIVRET (2026-10-24) : le pictogramme de l'ÉTAT de la porte, la porte de pierre fermée ayant le sien.
                $porte['symbole_url'] = app(BibliothequeImages::class)->urlSymbolePorte($porte['etat'], $porte['verrou'] ?? null, $porte['habillage']);

                // ROTATION du pictogramme (2026-10-24) : 90 quand la porte relie l'est et l'ouest, 0 au nord-sud — décidée
                // ici, lue par `SymboleCarte` (`tourne`), jamais recalculée côté client. Toujours présente.
                $porte['symbole_rotation'] = MoteurPortes::rotationSymbole($p);

                // PORTES D'UN LIVRET (mode classique, lot E2) : la porte assiégée publie ses points de vie, la porte qu'on
                // frappe le dit — clés présentes seulement sur ces portes-là.
                if (is_array($p['assiegee'] ?? null)) {
                    $porte['assiegee'] = ['pv' => (int) ($p['pv_assiegee'] ?? $p['assiegee']['pv']), 'pv_max' => (int) $p['assiegee']['pv']];
                }
                if (\App\Partie\Classique\PortesSpeciales::aFrapper($p)) {
                    $porte['a_frapper'] = true;
                }

                return $porte;
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{x: int, y: int, etat: string, nom: string}>
     */
    private function pieges(Carte $carte): array
    {
        $connus = collect($carte->grille['pieges'] ?? [])
            ->filter(fn (array $entree) => in_array($entree['etat'] ?? null, [
                MoteurPieges::ETAT_DETECTE, MoteurPieges::ETAT_DESARME, MoteurPieges::ETAT_DECLENCHE,
                // Fosse OUVERTE (2026-09-27) : un trou déjà déclenché, distinct
                // d'un piège détecté intact — publiée sous son propre état.
                MoteurPieges::ETAT_FOSSE_OUVERTE,
                // Mare d'acide (chantier EXT-CRYPTE, 2026-10-23) : reste au sol, armée et connue — publiée
                // sous son propre état, pour que la carte ne la dessine pas comme une fosse.
                MoteurPieges::ETAT_MARE,
                // Bloc permanent (Chute de blocs) : DOIT rester visible pour
                // toujours, sinon la table et la manette dessineraient un
                // passage libre là où le moteur bloque déjà le mouvement et la
                // vue (`FabriqueGrille::pour()`) — un piège invisible qui
                // barre le donjon, exactement le défaut déjà payé par les
                // leviers et le mur de glace.
                MoteurPieges::ETAT_BLOC,
                // LIANES AGRIPPANTES qui TIENNENT un héros (Jungles of Delthrak
                // p. 4) : encore là jusqu'à l'action qui les détruit — un héros
                // immobilisé sur une case que la carte montrerait vide serait
                // un effet automatique que rien n'annonce.
                MoteurPieges::ETAT_RETIENT,
            ], true));

        $noms = Piege::query()
            ->whereIn('id', $connus->pluck('piege_id')->filter()->unique())
            ->pluck('nom', 'id');

        $biblio = app(BibliothequeImages::class);

        return $connus
            ->map(fn (array $entree) => [
                'x' => (int) $entree['x'],
                'y' => (int) $entree['y'],
                'etat' => (string) $entree['etat'],
                'nom' => $noms[$entree['piege_id']] ?? 'Piège',
                'image_url' => $biblio->urlPiege($entree['piege_id'] ?? null, $noms[$entree['piege_id']] ?? 'Piège'),
                // SYMBOLE DE LIVRET (2026-10-24) : le pictogramme de son nom, dans les seuls états où une icône se lit (`urlSymbolePiege`).
                'symbole_url' => $biblio->urlSymbolePiege($noms[$entree['piege_id']] ?? null, (string) $entree['etat']),
                // LAME BALANÇOIRE (Against the Ogre Horde p. 4-5) : les cases
                // de la zone, publiées UNIQUEMENT une fois le piège lui-même
                // connu (même garde que `$connus` ci-dessus) — jamais avant,
                // sinon la zone d'un piège encore CACHÉ trahirait sa présence
                // avant toute fouille.
                ...(isset($entree['zone']) ? ['zone' => array_map(
                    fn (array $z) => ['x' => (int) $z['x'], 'y' => (int) $z['y']],
                    (array) $entree['zone'],
                )] : []),
            ])
            ->values()
            ->all();
    }

    /**
     * Mobilier (doc 17) des salles DÉCOUVERTES uniquement — un meuble n'a pas
     * d'état « caché »/« détecté » comme un piège, il est simplement dans le
     * brouillard ou non : filtrer par `$decouvertes` évite de trahir le plan
     * d'une salle jamais visitée à travers un marqueur flottant sur la case
     * `b` (contrat, même principe que le filtre `portes` juste au-dessus).
     *
     * ⚠ **Sans `salle` (2026-10-06)** : un mur magique posé EN COURS DE
     * QUÊTE (`MoteurMobilier::poserMurMagique()`) peut tomber en COULOIR, qui
     * n'a pas d'index de salle — exactement le trou déjà connu pour les
     * leviers de couloir (2026-09-11, « on en déduisait la salle par les
     * coordonnées, alors que le brouillard répond directement »). Une entrée
     * `salle: null` est donc affichée dès que sa CASE n'est plus dans le
     * brouillard, au lieu de ne JAMAIS s'afficher.
     *
     * @param  list<int>  $decouvertes
     * @param  list<list<string>>  $cases  grille DÉJÀ passée au brouillard
     * @return list<array{x: int, y: int, l: int, h: int, nom: string, bloque_mouvement: bool, bloque_vue: bool, pv_body: ?int, defense_dice: ?int, pv_restants: ?int}>
     */
    private function mobilier(Carte $carte, array $decouvertes, array $cases): array
    {
        $visibles = collect($carte->grille['mobilier'] ?? [])
            // ⚠ Une pièce MISE EN PIÈCES disparaît de la carte de table : elle
            // ne bloque plus rien (`FabriqueGrille`), et continuer à la dessiner
            // ferait croire au groupe qu'un obstacle barre encore le passage.
            ->reject(fn (array $entree) => MoteurMobilier::estDetruite($entree))
            ->filter(function (array $entree) use ($decouvertes, $cases) {
                $salle = $entree['salle'] ?? null;

                if ($salle !== null) {
                    return in_array($salle, $decouvertes, true);
                }

                return ($cases[$entree['y']][$entree['x']] ?? 'b') !== 'b';
            });

        $catalogue = Mobilier::query()
            ->whereIn('id', $visibles->pluck('mobilier_id')->filter()->unique())
            ->get(['id', 'nom', 'largeur', 'hauteur', 'bloque_mouvement', 'bloque_vue', 'pv_body', 'defense_dice'])
            ->keyBy('id');

        return $visibles
            ->map(function (array $entree) use ($catalogue) {
                $type = $catalogue[$entree['mobilier_id']] ?? null;

                return [
                    'x' => (int) $entree['x'],
                    'y' => (int) $entree['y'],
                    'l' => (int) $entree['l'],
                    'h' => (int) $entree['h'],
                    'nom' => $type?->nom ?? 'Meuble',
                    // Deux propriétés INDÉPENDANTES (doc 17, portage) : une table
                    // bloque le passage mais on voit par-dessus, une bibliothèque
                    // bloque les deux. Ne jamais les refusionner en un seul champ.
                    'bloque_mouvement' => $type?->bloque_mouvement ?? true,
                    'bloque_vue' => $type?->bloque_vue ?? false,
                    // PV/défense (2026-10-04, décision publiée par le serveur
                    // plutôt que « disponible »/« non » re-dérivé côté client) :
                    // `null` = ce meuble ne se détruit pas au combat. `pv_restants`
                    // n'apparaît qu'aux côtés d'un `pv_body` non nul — un meuble
                    // ORDINAIRE ne porte pas une barre de vie qu'il n'a pas.
                    'pv_body' => $type?->pv_body,
                    'defense_dice' => $type?->defense_dice,
                    'pv_restants' => $type !== null && $type->pv_body !== null
                        ? MoteurMobilier::pvRestants($entree, $type)
                        : null,
                    // Le mobilier était la seule couche de la carte sans
                    // illustration publiée (2026-08-27), alors qu'une pièce se
                    // fouille et se fracasse comme un piège se désamorce.
                    'image_url' => app(BibliothequeImages::class)->urlMobilier($type?->id, $type?->nom),
                    // SYMBOLE DE LIVRET (2026-10-24) : le pictogramme du meuble, sur son emprise (`l`×`h`).
                    'symbole_url' => app(BibliothequeImages::class)->urlSymboleMobilier($type?->nom),
                    // ROTATION du pictogramme (2026-10-24) : décidée ici, pas dans le client. 90 quand le meuble est posé
                    // couché alors que son catalogue le dessine debout (ou l'inverse) — voir MoteurMobilier::rotationSymbole().
                    'symbole_rotation' => $type === null
                        ? 0
                        : MoteurMobilier::rotationSymbole((int) $entree['l'], (int) $entree['h'], $type),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Leviers visibles : ceux dont la CASE n'est pas dans le brouillard.
     *
     * ⚠ Une entrée de levier ne porte PAS sa salle (`{x, y, levier_id}`, format
     * d'origine). On en déduisait la salle par les coordonnées — et un levier de
     * COULOIR, qui n'a pas d'index de salle, était donc toujours montré. Le
     * brouillard, lui, répond directement à la question (« cette case est-elle
     * vue ? ») sans rien redériver. Publier sans filtrer ferait apparaître un
     * marqueur par-dessus le brouillard, et révélerait l'emplacement d'un
     * mécanisme que le groupe n'a pas encore atteint.
     *
     * ⚠ La difficulté publiée est la difficulté EFFECTIVE, plafonnée au meilleur
     * Body du groupe exactement comme `MenuMoteur` le fait. Publier la valeur
     * brute ferait annoncer « difficulté 3 » sur la carte à un groupe à qui le
     * menu proposera « difficulté 2 » — deux chiffres pour un même levier, et le
     * joueur n'a aucun moyen de savoir lequel s'applique.
     *
     * @param  list<list<string>>  $cases  grille DÉJÀ passée au brouillard
     * @return list<array{x: int, y: int, difficulte: int}>
     */
    private function leviers(Carte $carte, array $cases): array
    {
        // Une seule interrogation de la compagnie pour toute la couche : le
        // plafond est le même pour tous les leviers de la carte.
        $quete = $carte->quete;

        return collect($carte->grille['leviers'] ?? [])
            ->filter(function (array $levier) use ($cases) {
                // ⚠ On lit LE BROUILLARD, plus l'index de salle. L'ancienne
                // règle montrait TOUJOURS un levier de couloir, au motif qu'« un
                // couloir traversé est de toute façon visible » — vrai en
                // général, faux précisément là où ça compte : derrière un
                // passage secret non trouvé, le couloir n'est pas visible et le
                // marqueur trahissait son existence.
                //
                // Le brouillard répond déjà exactement à la question posée
                // (« cette case est-elle vue ? »), salle ou couloir, sans avoir
                // à la redériver — et il reste vrai le jour où une salle sera
                // découverte autrement qu'en ouvrant sa porte.
                return ($cases[(int) $levier['y']][(int) $levier['x']] ?? 'b') !== 'b';
            })
            ->map(fn (array $l) => [
                'x' => (int) $l['x'],
                'y' => (int) $l['y'],
                // ⚠ `levier_id` N'EST PAS PUBLIÉ (René, 2026-09-11). Il l'était,
                // alors que la PORTE n'annonce que le TYPE de son verrou
                // (`verrou: 'levier'`) et jamais lequel l'ouvre : le joueur
                // lisait des identifiants qui ne se raccordaient à rien — la
                // moitié d'un appariement, pire que zéro ou que deux. On
                // découvre quel levier ouvre quelle porte EN L'ACTIONNANT.
                // L'appariement reste serveur (`resoudreActionnerLevier()`), où
                // il est re-validé : il n'a jamais eu besoin du client.
                'difficulte' => DifficulteBody::plafonnee($quete, (int) ($l['difficulte'] ?? 2)),
                'image_url' => app(BibliothequeImages::class)->urlLevier(),
                // SYMBOLE DE LIVRET (2026-10-24) : l'octogone du levier porte son pictogramme.
                'symbole_url' => app(BibliothequeImages::class)->urlSymboleLevier(),
            ])
            ->values()
            ->all();
    }

    /**
     * MURS DE GLACE visibles (doc 18 §4 — *Ice Wall*, sort du boss).
     *
     * Couche `carte.grille['glace']`, DISTINCTE du catalogue `terrains` (voir
     * `FabriqueGrille::pour()` et `MoteurDread::sortDreadMurDeGlace()` pour
     * la raison) — mais publiée selon EXACTEMENT le même critère que lui et
     * que les leviers : une case de glace n'a pas d'index de salle à dériver
     * (un mur peut être posé en couloir), le brouillard répond directement à
     * « cette case est-elle vue ? ».
     *
     * ⚠ `cranes` (5 le brisent) est publié : un mur qu'on frappe sans voir
     * céder est un effet automatique que rien n'annonce. `source_instance_id`
     * ne l'est PAS — c'est l'entretien du sort, pas une information de jeu.
     *
     * @param  list<list<string>>  $cases  grille DÉJÀ passée au brouillard
     * @return list<array{x: int, y: int, cranes: int}>
     */
    private function glace(Carte $carte, array $cases): array
    {
        return collect($carte->grille['glace'] ?? [])
            ->filter(fn (array $c) => ($cases[(int) $c['y']][(int) $c['x']] ?? 'b') !== 'b')
            ->map(fn (array $c) => [
                'x' => (int) $c['x'],
                'y' => (int) $c['y'],
                'cranes' => (int) ($c['cranes'] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * LES MURS EN ARÊTES visibles (`cartes.grille.murs`) : `[{x, y, cote}]`, le mur séparant la case (x, y) de sa voisine
     * EST (`e`) ou SUD (`s`). Vide pour une carte à murs en cases.
     *
     * Sous le brouillard : un mur est publié quand l'UNE de ses deux cases est visible — on voit le mur de la salle où
     * l'on se tient, pas ce qu'il y a derrière. Un passage secret NON TROUVÉ posé sur une arête est publié ici comme
     * un mur ordinaire : rien ne le trahit.
     *
     * @param  list<list<string>>  $cases  grille DÉJÀ passée au brouillard
     * @return list<array{x: int, y: int, cote: string}>
     */
    private function murs(Carte $carte, array $cases): array
    {
        $aretes = (array) ($carte->grille['murs'] ?? []);

        foreach ((array) ($carte->grille['portes'] ?? []) as $porte) {
            if (Grille::porteSurArete($porte)
                && ($porte['etat'] ?? null) === MoteurPortes::ETAT_SECRETE && ! ($porte['revele'] ?? false)) {
                $aretes[] = $porte;
            }
        }

        $visible = fn (array $c): bool => ! in_array($cases[$c['y']][$c['x']] ?? 'b', ['b', 'm'], true);
        $publies = [];

        foreach ($aretes as $arete) {
            if (! isset($arete['x'], $arete['y'])) {
                continue;
            }
            [$a, $b] = Grille::casesPorte($arete);
            if ($visible($a) || $visible($b)) {
                $publies[] = ['x' => (int) $arete['x'], 'y' => (int) $arete['y'], 'cote' => (string) ($arete['cote'] ?? 'e')];
            }
        }

        return $publies;
    }

    /**
     * LES REPÈRES D'ACCÈS d'une quête construite — par où l'on est entré, par où l'on sort (`quetes.acces`).
     *
     * Une entrée de liste par accès que `escalier` ne dessine pas déjà : une PORTE d'entrée ou de sortie (posée sur le
     * bord `cote` de sa case), et un ESCALIER de sortie distinct de l'entrée (son bloc 2×2). Le `role` et le `libelle` sont
     * décidés ici ; l'écran ne déduit ni l'un ni l'autre, et ne recalcule aucune géométrie.
     *
     * ⚠ Sous le MÊME brouillard que l'escalier : un accès n'est publié que si l'une de ses cases est visible. Une porte
     * de sortie au fond d'une salle inconnue n'est pas montrée — pas de carte dévoilée d'avance.
     *
     * @param  list<list<string>>  $cases  grille DÉJÀ passée au brouillard
     * @return list<array<string, mixed>>
     */
    private function acces(?Quete $quete, array $cases): array
    {
        $acces = $quete?->acces;
        if (! is_array($acces) || ! isset($acces['entree'], $acces['sortie'])) {
            return [];
        }

        $meme = $acces['entree'] == $acces['sortie'];
        $roles = $meme ? [['entree_sortie', $acces['entree']]] : [['entree', $acces['entree']], ['sortie', $acces['sortie']]];
        // FAUSSES PORTES DE SORTIE : publiées EXACTEMENT comme la porte de sortie tant qu'on ne les a pas essayées — même
        // rôle, même libellé, rien qui les trahisse dans le payload. Révélées, elles deviennent `fausse_sortie`.
        foreach ((array) ($acces['fausses_sorties'] ?? []) as $fausse) {
            $roles[] = [empty($fausse['revelee']) ? 'sortie' : 'fausse_sortie', $fausse];
        }
        // QUÊTE DOUBLE (lot K5p) : le passage de la principale vers l'autre moitié. (La seconde revient par son départ,
        // déjà dessiné ; dans une seconde moitié, l'entrée n'est donc pas « l'entrée et la sortie » du donjon.)
        if (is_array($acces['passage'] ?? null)) {
            $roles[] = ['passage', $acces['passage']];
        }
        $publies = [];

        foreach ($roles as [$role, $a]) {
            // LA SORTIE CACHÉE (lot E1) : rien n'est publié tant que son drapeau n'est pas posé.
            if ($role === 'sortie' && $quete->sortieCachee()) {
                continue;
            }
            $porte = ($a['type'] ?? null) === 'porte';
            // L'escalier d'ENTRÉE est déjà dessiné par `carte.escalier`.
            if (! $porte && $role !== 'sortie' && $role !== 'passage') {
                continue;
            }

            $visible = false;
            foreach ((array) ($a['cases'] ?? []) as $c) {
                $visible = $visible || (($cases[(int) $c['y']][(int) $c['x']] ?? 'b') !== 'b');
            }
            if (! $visible) {
                continue;
            }

            $premiere = $a['cases'][0];
            $publies[] = [
                'role' => $role,
                'type' => $porte ? 'porte' : 'escalier',
                'libelle' => match (true) {
                    $role === 'fausse_sortie' => 'Fausse porte — elle ne s\'ouvre pas',
                    $role === 'passage' => 'Passage vers '.$quete->titreDeLAutreMoitie(),
                    $porte && $role === 'entree' => 'Porte d\'entrée',
                    // LA SORTIE VERROUILLÉE (2026-11-20) : dite tant que le verrou tient (`Classique\VerrouDeSortie`).
                    $porte && $role === 'sortie' && is_array($a['verrou'] ?? null) && empty($a['deverrouillee']) => 'Porte de sortie — verrouillée',
                    $porte && $role === 'sortie' => 'Porte de sortie',
                    $porte => 'Porte d\'entrée et de sortie',
                    default => 'Escalier de sortie',
                },
                // Où le dessiner : le bord `cote` de la case (x, y) pour une porte, ou le bloc 2×2 d'un escalier.
                'x' => $porte ? (int) $a['porte']['x'] : (int) $premiere['x'],
                'y' => $porte ? (int) $a['porte']['y'] : (int) $premiere['y'],
                'l' => $porte ? 1 : 2,
                'h' => $porte ? 1 : 2,
                'cote' => $porte ? (string) $a['porte']['cote'] : null,
                'symbole_url' => $porte ? null : app(BibliothequeImages::class)->urlSymboleEscalier(),
            ];
        }

        return $publies;
    }

    /**
     * Escalier d'entrée (chantier escalier-entrée, 2026-10-05) : `null`
     * absente/vide (carte sans la couche, ou entièrement sous le brouillard —
     * en pratique jamais, la salle 0 est toujours découverte).
     *
     * @param  list<list<string>>  $cases  grille DÉJÀ passée au brouillard
     * @return array{x: int, y: int, l: int, h: int}|null
     */
    private function escalier(Carte $carte, array $cases): ?array
    {
        $bloc = $carte->grille['escalier'] ?? null;

        if (! is_array($bloc) || ! isset($bloc['x'], $bloc['y'])) {
            return null;
        }

        $l = (int) ($bloc['l'] ?? 1);
        $h = (int) ($bloc['h'] ?? 1);

        for ($dy = 0; $dy < $h; $dy++) {
            for ($dx = 0; $dx < $l; $dx++) {
                if (($cases[(int) $bloc['y'] + $dy][(int) $bloc['x'] + $dx] ?? 'b') !== 'b') {
                    // SYMBOLE DE LIVRET (2026-10-24) : le pictogramme de l'escalier, posé sur son emprise 2×2.
                    return [
                        'x' => (int) $bloc['x'], 'y' => (int) $bloc['y'], 'l' => $l, 'h' => $h,
                        'symbole_url' => app(BibliothequeImages::class)->urlSymboleEscalier(),
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Terrain visible (doc 18 §4, phase 4a) : le SEUL critère est le
     * brouillard de la case, exactement comme les leviers — et pour la même
     * raison. Une entrée ne porte PAS son index de salle
     * (`{x, y, terrain_id}` [+ `paire_id` pour les tunnels], même format
     * d'origine que `leviers` — `{x, y, levier_id}`) : un tunnel ou une case
     * de glace posée en COULOIR n'a pas d'index de salle à dériver, où le
     * brouillard répond directement à « cette case est-elle vue ? ».
     *
     * @param  list<list<string>>  $cases  grille DÉJÀ passée au brouillard
     * @return list<array{x: int, y: int, terrain_id: int, nom: string, cout_deplacement: int, bloque_mouvement: bool, bloque_vue: bool, paire_id: ?string, groupe_id: ?string, ancre: bool, etendue: ?array{x: int, y: int, l: int, h: int}, entravant: bool, interdit_arret: bool, pont: bool, image_url: ?string, symbole_url: ?string}>
     */
    private function terrain(Carte $carte, array $cases): array
    {
        // E5, LA TUILE POSÉE AU PREMIER PAS (carte construite, 2026-11-18 — *The Frozen Horror* p. 3 : « Do not place a
        // slippery ice tile on the gameboard until a hero steps on the appropriate square ») : une tuile `cachee` ne paraît
        // qu'une fois sa case foulée par un héros — les passages que retient déjà `Quete::noterPassageSurCase()`. Son effet,
        // lui, joue dès ce premier pas : c'est le pas qui la pose.
        $foulees = (array) data_get($carte->quete?->drapeaux, '_passages', []);
        $visibles = collect($carte->grille['terrain'] ?? [])
            ->filter(fn (array $entree) => ($cases[(int) $entree['y']][(int) $entree['x']] ?? 'b') !== 'b')
            ->filter(fn (array $entree) => empty($entree['cachee']) || ! empty($foulees["{$entree['x']},{$entree['y']}"]));

        $catalogue = Terrain::query()
            ->whereIn('id', $visibles->pluck('terrain_id')->filter()->unique())
            ->get(['id', 'nom', 'cout_deplacement', 'bloque_mouvement', 'bloque_vue', 'effet', 'motif'])
            ->keyBy('id');

        $entrees = $visibles
            ->map(function (array $entree) use ($catalogue) {
                $type = $catalogue[$entree['terrain_id']] ?? null;

                return [
                    'x' => (int) $entree['x'],
                    'y' => (int) $entree['y'],
                    'terrain_id' => (int) $entree['terrain_id'],
                    'nom' => $type?->nom ?? 'Terrain',
                    // Plaque (bloc ou motif, 2026-10-24) : le groupe commun aux cases d'une même pose ; `null` hors plaque.
                    // `ancre` est posé ensuite par `marquerAncresDePlaques()`, sur UNE case par groupe.
                    'groupe_id' => isset($entree['groupe_id']) ? (string) $entree['groupe_id'] : null,
                    'cout_deplacement' => (int) ($type?->cout_deplacement ?? 1),
                    // Deux propriétés INDÉPENDANTES (comme le mobilier, doc 17
                    // §portage / doc 18 §4) : ne jamais les refusionner.
                    'bloque_mouvement' => $type?->bloque_mouvement ?? false,
                    'bloque_vue' => $type?->bloque_vue ?? false,
                    'paire_id' => isset($entree['paire_id']) ? (string) $entree['paire_id'] : null,
                    // DÉCISIONS (Jungles of Delthrak p. 4), publiées plutôt que
                    // laissées à re-déduire d'un nom ou d'un coût : le client ne
                    // peut pas savoir qu'une case à 2 points est du terrain
                    // GÊNANT (qu'Agile, un talent ou les Bracers ignorent) plutôt
                    // qu'une rivière gelée (qu'ils n'ignorent pas), ni qu'une
                    // Mare ou un Brasier se traverse sans qu'on puisse s'y arrêter.
                    'entravant' => ! empty($type?->effet['entravant']),
                    'interdit_arret' => ! empty($type?->effet['interdit_arret']),
                    // PONT DE GLACE (lot 4, 2026-11-13) : la case est un pont posé par le parchemin (`MoteurTerrain::poserPont()`).
                    // Décision publiée : le client la dessine comme un pont, il ne la déduit ni du nom ni du coût.
                    'pont' => ! empty($type?->effet['pont']),
                    // CE QUE FAIT la case, en phrases (verdict Jungle 2026-10-10 §3 : le terrain
                    // « entravant » n'avait aucun texte joueur). Même traducteur que `/guide`
                    // (`MotsClesTerrain::avantages()`) : la légende le lit, elle ne l'écrit plus.
                    'avantages' => MotsClesTerrain::avantages((array) ($type?->effet ?? []), (int) ($type?->cout_deplacement ?? 1)),
                    'image_url' => app(BibliothequeImages::class)->urlTerrain($type?->id, $type?->nom),
                ];
            })
            ->values()
            ->all();

        // SYMBOLE DE LIVRET (2026-10-24, répétition sur chaque case : René). Trois cas, décidés ici où les groupes sont connus :
        //  - une case ISOLÉE (sans groupe) porte le sien ;
        //  - une PLAQUE RÉPÉTÉE (`motif` : Jungle, Toile, Sable) porte le sien sur CHAQUE case, à l'intérieur de sa teinte ;
        //  - un BLOC FIXE (Mare, Brasier : `motif` nul, un seul dessin du livret) ne porte son dessin que sur son ANCRE, et
        //    ce dessin couvre l'emprise entière (`etendue`), comme un meuble sur sa silhouette — pas quatre petits bassins.
        // Sans fichier, rien n'est publié : la plaque garde son icône Material unique sur l'ancre (repli inchangé, `etendue`
        // compris). Le client dessine ce qu'il reçoit ; il ne sait ni quelle est la famille, ni quelle case porte le dessin.
        $biblio = app(BibliothequeImages::class);

        return array_map(function (array $entree) use ($catalogue, $biblio) {
            $image = $biblio->urlSymboleTerrain($entree['nom']);
            $repetee = $entree['groupe_id'] !== null && ($catalogue[$entree['terrain_id']] ?? null)?->motif !== null;
            $portee = $image !== null && ($entree['groupe_id'] === null || $repetee || $entree['ancre']);

            return [
                ...$entree,
                'symbole_url' => $portee ? $image : null,
                // Un motif qui porte son dessin sur chaque case n'a plus d'étendue : celle-ci ne sert plus qu'à l'icône de repli.
                'etendue' => $repetee && $image !== null ? null : $entree['etendue'],
            ];
        }, $this->marquerAncresDePlaques($entrees));
    }

    /**
     * PLAQUES DE TERRAIN (Jungles of Delthrak, 2026-10-24) : UNE case par groupe est l'ANCRE, qui porte l'icône de REPLI (sans
     * pictogramme) et le dessin d'un bloc fixe. Les pictogrammes, eux, sont posés case par case par `terrain()`.
     *
     * `ancre` vaut `true` sur la case du groupe la plus proche du centre de sa boîte, PARMI LES CASES VISIBLES (le brouillard
     * a déjà filtré). La table et la manette dessinent l'icône là où la décision est publiée — elles ne recalculent ni le
     * centre ni le groupe. Une case sans groupe porte `ancre: false`. Égalité : la première case dans l'ordre de la carte.
     * `etendue` (sur l'ancre seulement) : le rectangle des cases visibles du groupe s'il est PLEIN ; `terrain()` le retire
     * pour un motif qui porte son pictogramme sur chaque case.
     *
     * @param  list<array<string, mixed>>  $entrees
     * @return list<array<string, mixed>>
     */
    private function marquerAncresDePlaques(array $entrees): array
    {
        $parGroupe = [];

        foreach ($entrees as $index => $entree) {
            $entrees[$index]['ancre'] = false;
            $entrees[$index]['etendue'] = null;

            if ($entree['groupe_id'] !== null) {
                $parGroupe[$entree['groupe_id']][] = $index;
            }
        }

        foreach ($parGroupe as $indices) {
            $xs = array_map(fn (int $i) => $entrees[$i]['x'], $indices);
            $ys = array_map(fn (int $i) => $entrees[$i]['y'], $indices);
            $cx = (min($xs) + max($xs)) / 2;
            $cy = (min($ys) + max($ys)) / 2;

            $meilleur = $indices[0];
            $distance = INF;

            foreach ($indices as $index) {
                $d = abs($entrees[$index]['x'] - $cx) + abs($entrees[$index]['y'] - $cy);

                if ($d < $distance) {
                    $distance = $d;
                    $meilleur = $index;
                }
            }

            $entrees[$meilleur]['ancre'] = true;

            // ÉTENDUE (2026-10-24) : quand les cases VISIBLES remplissent leur rectangle (bloc 2×2, bande, ligne), l'icône se
            // CENTRE sur tout le rectangle — sans quoi elle tombait dans le coin haut-gauche d'une Mare. Une forme qui ne
            // le remplit pas (un L) garde l'icône sur sa case d'ancre : un centre de boîte y tomberait hors de la plaque.
            $l = max($xs) - min($xs) + 1;
            $h = max($ys) - min($ys) + 1;

            if (count($indices) === $l * $h) {
                $entrees[$meilleur]['etendue'] = ['x' => min($xs), 'y' => min($ys), 'l' => $l, 'h' => $h];
            }
        }

        return $entrees;
    }

    /**
     * Épreuves visibles : celles des salles découvertes (doc 14, 2026-08-24).
     *
     * Une épreuve est un ancrage à JET D'ATTRIBUT — c'est par elle que le moteur
     * émet enfin des jets de contexte `savoir` et `social_peur`, qui n'avaient
     * plus aucun producteur depuis la suppression de `MenuChoix`.
     *
     * @param  list<int>  $decouvertes
     * @return list<array<string, mixed>>
     */
    private function epreuves(Carte $carte, array $decouvertes): array
    {
        $visibles = collect($carte->grille['epreuves'] ?? [])
            ->filter(fn (array $entree) => in_array($entree['salle'] ?? null, $decouvertes, true));

        $catalogue = Epreuve::query()
            ->whereIn('id', $visibles->pluck('epreuve_id')->filter()->unique())
            ->get(['id', 'nom', 'description', 'attribut', 'difficulte'])
            ->keyBy('id');

        return $visibles
            ->map(function (array $entree) use ($catalogue) {
                $type = $catalogue[$entree['epreuve_id']] ?? null;

                return [
                    'x' => (int) $entree['x'],
                    'y' => (int) $entree['y'],
                    'nom' => $type?->nom ?? 'Épreuve',
                    'description' => $type?->description,
                    'attribut' => $type?->attribut,
                    // ⚠ La difficulté BRUTE : le plafond du groupe
                    // (`DifficulteBody`) s'applique au menu, qui est le seul
                    // endroit où le héros qui tente est connu.
                    'difficulte' => (int) ($type?->difficulte ?? 1),
                    'tentee_par' => array_map('intval', (array) ($entree['tentee_par'] ?? [])),
                    'image_url' => app(BibliothequeImages::class)->urlEpreuve($type?->id, $type?->nom),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Alliés recrutés actifs (3.5) : rendus comme entités `allie` sur la carte.
     *
     * @return list<array<string, mixed>>
     */
    private function allies(Groupe $groupe): array
    {
        return $groupe->mercenaires()
            ->where('etat', 'actif')
            ->whereNotNull('position_x')
            ->with('mercenaire')
            ->orderBy('id')
            ->get()
            ->map(fn (GroupeMercenaire $a) => [
                'type' => 'allie',
                'id' => $a->id,
                'nom' => $a->mercenaire->nom,
                'x' => $a->position_x,
                'y' => $a->position_y,
                'pv_body' => (int) $a->pv_body,
                'pv_body_max' => (int) $a->mercenaire->pv_body,
                'animal' => (bool) $a->mercenaire->animal,
                // Dés de la fiche de stats, ouverte depuis la barre
                // d'initiative (2026-10-01) — comme pour un héros ou un monstre.
                'des_attaque' => (int) $a->mercenaire->attaque,
                'des_defense' => (int) $a->mercenaire->defense,
                // Le jeton de carte l'affiche déjà quand il existe
                // (`entitesVersFigurines` lit `image_url`) — 2026-10-01.
                'image_url' => app(BibliothequeImages::class)->urlMercenaire($a->mercenaire_id, $a->mercenaire->nom),
                // JETON DE LIVRET de l'allié (2026-10-30), décidé ici comme celui d'un monstre.
                ...$this->symboleDAllie($a->mercenaire->nom),
            ])
            ->values()
            ->all();
    }

    /**
     * Le captif d'une mission « secourir » (chantier 3b, 2026-10-04), tant
     * qu'il n'est PAS encore libéré (`etat: 'captif'` — une fois libéré, il
     * devient un allié ordinaire et {@see self::allies()} le rend). Caché
     * tant que sa SALLE n'est pas découverte — même garde que les monstres
     * dormants (`Salles::indexDe()`, point de passage unique) : sans elle, un
     * marqueur visible sur une carte encore noire serait le brouillard
     * contourné par la porte de derrière.
     *
     * @return list<array<string, mixed>>
     */
    private function captifs(Quete $quete): array
    {
        $salles = (array) data_get($quete->carte?->grille, 'salles', []);
        $decouvertes = $quete->sallesDecouvertes();

        return GroupeMercenaire::where('groupe_id', $quete->groupe_id)
            ->where('etat', 'captif')
            ->whereNotNull('position_x')
            ->with('mercenaire')
            ->orderBy('id')
            ->get()
            ->filter(function (GroupeMercenaire $c) use ($salles, $decouvertes) {
                $salle = Salles::indexDe($salles, (int) $c->position_x, (int) $c->position_y);

                return $salle !== null && in_array($salle, $decouvertes, true);
            })
            ->map(fn (GroupeMercenaire $c) => [
                'type' => 'captif',
                'id' => $c->id,
                'nom' => $c->mercenaire->nom,
                'x' => $c->position_x,
                'y' => $c->position_y,
                'pv_body' => (int) $c->pv_body,
                'pv_body_max' => (int) $c->mercenaire->pv_body,
                'image_url' => app(BibliothequeImages::class)->urlMercenaire($c->mercenaire_id, $c->mercenaire->nom),
                // Le captif porte DÉJÀ son jeton de livret (la tuile du Prospecteur, de la Princesse) : c'est la même figure
                // avant et après sa libération, seul l'anneau change (ambre, puis bleu).
                ...$this->symboleDAllie($c->mercenaire->nom),
            ])
            ->values()
            ->all();
    }

    /**
     * Le JETON d'un allié ou d'un captif (2026-10-30) — le pendant de {@see self::symboleDeMonstre()} : `symbole_url` (`null`
     * sans jeton : le client garde le portrait), `symbole_forme` (`tuile` | `rond` | `null`) et `symbole_rotation` (toujours
     * 0 : aucun allié n'occupe deux cases). Toujours présents. Registre : `config/symboles_allies.php`.
     *
     * @return array{symbole_url: ?string, symbole_forme: ?string, symbole_rotation: int}
     */
    private function symboleDAllie(string $nom): array
    {
        $biblio = app(BibliothequeImages::class);

        return [
            'symbole_url' => $biblio->urlSymboleAllie($nom),
            'symbole_forme' => $biblio->formeSymboleAllie($nom),
            'symbole_rotation' => 0,
        ];
    }

    /**
     * Alliés recrutés actifs, indépendamment de leur placement sur la carte
     * (contrairement à `allies()`, qui n'expose que ceux posés en quête). Sert
     * au hub : la manette liste les recrues et sait si un animal est déjà pris.
     *
     * @return list<array<string, mixed>>
     */
    private function mercenairesRecrutes(Groupe $groupe): array
    {
        return $groupe->mercenaires()
            ->where('etat', 'actif')
            ->with('mercenaire')
            ->orderBy('id')
            ->get()
            ->map(fn (GroupeMercenaire $a) => [
                'id' => $a->id,
                'mercenaire_id' => $a->mercenaire_id,
                'nom' => $a->mercenaire->nom,
                'type' => $a->mercenaire->type,
                'animal' => (bool) $a->mercenaire->animal,
                // Le compagnon OFFERT (Against the Ogre Horde) : sans entretien, pour toute la campagne.
                'offert' => (bool) $a->offert,
                'pv_body' => (int) $a->pv_body,
                'pv_body_max' => (int) $a->mercenaire->pv_body,
                'image_url' => app(BibliothequeImages::class)->urlMercenaire($a->mercenaire_id, $a->mercenaire->nom),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function heros(Groupe $groupe, Quete $quete): array
    {
        $etats = $quete->etatsPersonnages()->get()->keyBy('personnage_id');

        // CAPTIF PORTÉ (mode escorté, chantier « captifs-jetons »,
        // 2026-10-05) : le Prospecteur / la Princesse Millandriel n'ont pas
        // de case propre une fois libérés (`etat: 'porte'`) — « le captif
        // porté se voit sur la fiche/le jeton du héros qui le porte » (plan)
        // n'a donc qu'un seul endroit où se brancher, celui du PORTEUR.
        $captifsPortes = GroupeMercenaire::where('groupe_id', $groupe->id)
            ->where('etat', 'porte')
            ->whereNotNull('recruteur_personnage_id')
            ->with('mercenaire')
            ->get()
            ->keyBy('recruteur_personnage_id');

        $bourseParHeros = app(Bourses::class)->parHeros($groupe);
        // LA CHARGE (mode classique, lot K5k) : `entites[].charge` n'existe que pour une quête qui en a une.
        $chargeEtat = app(\App\Partie\Classique\Charge::class)->etat($quete);
        // QUÊTE DOUBLE (lot K5p) : les héros passés dans l'autre moitié, qui attendent les autres.
        $passeDouble = $quete->casesDuPassage() !== [];
        $passes = $passeDouble ? app(\App\Partie\Classique\QueteDouble::class)->passes($quete) : [];

        return $groupe->personnages()
            ->wherePivot('actif', true)
            ->orderBy('groupe_personnages.ordre_initiative')
            ->with('faveurs')
            ->get()
            ->map(function (Personnage $p) use ($etats, $captifsPortes, $bourseParHeros, $quete, $chargeEtat, $passeDouble, $passes) {
                $etat = $etats->get($p->id);
                $porte = $captifsPortes->get($p->id);

                return [
                    'type' => 'heros',
                    'id' => $p->id,
                    'nom' => $p->nom,
                    'classe' => $p->classe,
                    'niveau' => (int) $p->niveau,
                    // MANETTE À PLUSIEURS HÉROS (lot M1) : le PILOTE qui joue ce héros dans ce groupe — le propriétaire
                    // quand il ne l'a confié à personne. Publié, jamais re-dérivé : la manette ne lit pas `joueur_id`.
                    'pilote_joueur_id' => Groupe::piloteDuPivot($p),
                    // MODE CLASSIQUE : la bourse de CE héros, où va l'or qu'il trouve ; `null` au pot commun.
                    'bourse' => $bourseParHeros ? (int) $p->or : null,
                    // SORTI DU DONJON : le héros est dans le groupe mais plus dans la quête (il l'a quittée en personne).
                    // Publié pour que sa manette lui dise qu'il attend les autres, plutôt qu'un écran sans menu.
                    'sorti' => $etat === null && $quete->participe((int) $p->id) && ! $p->estMort() && ! in_array((int) $p->id, $passes, true),
                    // QUÊTE DOUBLE (lot K5p) : il a emprunté le passage et attend les autres — clé d'une quête double seule.
                    ...($passeDouble ? ['passe' => in_array((int) $p->id, $passes, true)] : []),
                    // Lot H1 (Heroic) : MORT pendant cette quête — hors du jeu, il reste au groupe jusqu'au hub.
                    'mort' => $p->estMort(),
                    // Lot H1 (Heroic) : à terre avec le jeton crâne — il mourra au début de son prochain tour.
                    'crane' => (bool) ($etat?->crane ?? false),
                    // SPECTATEUR (lot S1) : le héros n'est pas engagé dans cette quête (quête SOLO) — ni ligne d'état, ni
                    // menu, rien à risquer ni à gagner. Décision publiée : la manette ne la déduit pas d'un `x` nul.
                    'spectateur' => ! $quete->participe((int) $p->id),
                    // HORS PLATEAU (mode classique, René 2026-11-16) : le héros attend devant la porte d'entrée, sans case.
                    // Décision publiée : ni la carte ni la manette ne la déduisent d'un `x` nul.
                    'hors_plateau' => $etat !== null && $etat->horsPlateau(),
                    // LE DÉGUISEMENT (lot K6) : il porte son jeton — quête qui le permet seulement.
                    ...(\App\Partie\Classique\Deguisement::permis($quete) ? ['deguise' => (bool) ($etat?->deguise ?? false)] : []),
                    // LA CHARGE (lot K5k) : le nom de la charge que porte ce héros, sinon `null` — quête à charge seulement.
                    ...($chargeEtat !== null ? ['charge' => (int) ($chargeEtat['porteur_id'] ?? 0) === (int) $p->id ? $chargeEtat['nom'] : null] : []),
                    // Portrait unique du héros si généré, sinon image de classe.
                    'image_url' => app(BibliothequeImages::class)->urlHeros($p->id, $p->classe),
                    'x' => $etat?->position_x,
                    'y' => $etat?->position_y,
                    'pv_body' => (int) $p->pv_body,
                    'pv_body_max' => (int) $p->pv_body_max,
                    'pv_mind' => (int) $p->pv_mind,
                    'pv_mind_max' => (int) $p->pv_mind_max,
                    // Dés d'attaque / défense (équipement + talents inclus) : panneau
                    // de stats au clic sur l'ordre de jeu (table, C3).
                    //
                    // ⚠ ÉTAT DE CHOC (René 2026-10-01) : ces deux colonnes NE
                    // VALENT PLUS rien pendant le choc (« armor, weapons, and
                    // artifacts do not increase the dice »), donc les publier
                    // telles quelles mentirait sur ce que le résolveur va
                    // réellement lancer — la même règle que `attaque_supplementaire`
                    // : le serveur publie la DÉCISION, pas les ingrédients.
                    'des_attaque' => $p->estEnChoc() ? 1 : (int) $p->des_attaque,
                    'des_defense' => $p->estEnChoc() ? 2 : (int) $p->des_defense,
                    // …et le BONUS TEMPORAIRE des buffs actifs, relu sur l'effet
                    // du sort/de la potion source. Les colonnes ci-dessus ne
                    // portent que l'équipement et les talents : Peau de Pierre,
                    // Courage ou une Potion de force n'y apparaissaient nulle
                    // part, si bien qu'un joueur ne pouvait PAS vérifier le
                    // bonus qu'il venait de payer — la fiche affichait le même
                    // chiffre avant et après (constaté en partie réelle,
                    // 2026-08-06). Le moteur, lui, les ajoutait bien au jet.
                    'bonus_des_attaque' => $this->sorts->bonusDes($p, 'bonus_des_attaque'),
                    'bonus_des_defense' => $this->sorts->bonusDes($p, 'bonus_des_defense'),
                    'attribut_body' => (int) $p->attribut_body,
                    'attribut_mind' => (int) $p->attribut_mind,
                    'tombe' => (bool) ($etat?->tombe ?? false),
                    // ÉTAT DE CHOC (*Against the Ogre Horde* p. 9, René
                    // 2026-10-01) : DÉRIVÉ de `pv_mind`, jamais une colonne
                    // (`Personnage::estEnChoc()`, point de passage unique) —
                    // publié ici pour que le badge survive un rechargement de
                    // manette même si la ligne de fil qui l'a déclenché a
                    // défilé. ⚠ DISTINCT de `tombe` depuis ce même jour : un
                    // héros en choc reste DEBOUT, il joue juste avec 1 dé
                    // d'attaque / 2 de défense / sans d6 de mouvement.
                    'en_choc' => $p->estEnChoc(),
                    // Créneaux du tour (doc 03 §28) : la manette en a besoin pour
                    // GRISER une option dont le créneau vient d'être consommé.
                    // Sans eux, elle affichait un menu périmé et le joueur
                    // récoltait un 422 « Tu as déjà agi ce tour » — trois
                    // rapports de bug lors des tests de jeu venaient de là.
                    'a_joue' => (bool) ($etat?->a_joue ?? false),
                    'a_deplace' => (bool) ($etat?->a_deplace ?? false),
                    'a_agi' => (bool) ($etat?->a_agi ?? false),
                    // Potion d'héroïsme / Rage guerrière : une SECONDE attaque
                    // au-delà du créneau d'action normal (`ResolveurTour`,
                    // `$bonusHeroisme`). Sans ce drapeau, le miroir client
                    // (`ActionTab::creneauConsomme()`) ne pouvait pas savoir que
                    // l'option d'attaque restait légale après `a_agi` — le
                    // journal annonçait la seconde frappe, le bouton la
                    // refusait quand même (signalé en partie réelle, 2026-09-11).
                    'attaque_supplementaire' => (bool) ($etat?->attaque_supplementaire ?? false),
                    // ⚠ Ni `franchit_figures`, ni `ignore_terrain_entravant`, ni
                    // `franchit_mobilier`, ni `traverse_roche` : ces décisions de MOUVEMENT
                    // ne sont plus publiées sur l'entité (2026-10-15). Elles l'étaient pour
                    // que la manette cesse de re-déduire un talent, une pièce portée, un
                    // buff ou un sort ; depuis le 2026-10-10 le serveur publie la LISTE des
                    // cases atteignables (`se_deplacer.parametres.destinations`,
                    // `DeplacementHeros`), qui les contient déjà, et aucun écran ne lisait
                    // plus les drapeaux — une clé sans lecteur est une règle promise et
                    // jamais tenue. Le MOTEUR les lit toujours, à la source
                    // (`MoteurSorts::mobiliteCombatDisponible()`, `terrainEntravantIgnore()`,
                    // `mobilierFranchi()`, `traverseRoche()`), et le `traverse_roche` de
                    // l'APERÇU de trajet (`ResolveurTour::apercuDeplacement()`) reste publié.
                    // Les republier exige d'abord un lecteur ET un test en jeu qui l'épingle.
                    // RÉSERVE ARCANIQUE (talent du magicien) et Baguette de
                    // Rappel : un SECOND sort au-delà du créneau d'action, le
                    // pendant exact de la seconde attaque ci-dessus. Même
                    // maladie, signalée par l'agent qui corrigeait la première :
                    // ni publiée, ni lue, donc « Lancer un sort » se grisait
                    // après le premier lancer alors que le serveur l'acceptait.
                    //
                    // ⚠ On publie la DÉCISION, pas le drapeau brut. Le client ne
                    // peut pas décider seul : la condition serveur exige de
                    // savoir si le héros POSSÈDE le talent ou la pièce, ce que
                    // le payload ne dit nulle part — la lui faire re-dériver
                    // serait fabriquer un cinquième miroir, et c'est exactement
                    // la classe de défaut qu'on vient de payer quatre fois cette
                    // semaine. « Une décision prise côté serveur s'y publie
                    // plutôt que de se re-dériver côté client. »
                    'sort_bonus_disponible' => $etat !== null
                        && (bool) $etat->a_agi
                        && ! (bool) $etat->bonus_sort_utilise
                        && (app(Talents::class)->a($p, 'sort_supplementaire_par_tour')
                            || app(MoteurCharges::class)->pieceActive($p, 'second_sort_par_tour') !== null),
                    // Rejetons ACCROCHÉS (Jungles of Delthrak) : 1 PV automatique
                    // et indéfendable par jeton, à chaque fin de tour. Exposé
                    // parce qu'il DOIT se voir — c'est un dégât que rien
                    // n'annonce autrement, et c'est un compagnon adjacent qui
                    // doit décider de venir les détacher.
                    'jetons_rejeton' => (int) ($etat?->jetons_rejeton ?? 0),
                    // SABLES MOUVANTS (*The Mage of the Mirror* p. 29) : le héros ENLISÉ, qui ne
                    // ressortira qu'à son tour suivant. `null` hors des sables ; sinon la DÉCISION —
                    // combien d'objets il lui reste à abandonner, et la case où il ressortira
                    // (`MoteurSables::publier()`). Sans elle, un héros immobile sur une case de
                    // sable n'est qu'une figurine bloquée dont rien ne dit la cause.
                    'enlise' => MoteurSables::publier($etat),
                    // SOL MEUBLE (lot H des restes, 2026-10-29) : enlisé par un dé impair, jusqu'à un dé pair. Un booléen : la
                    // manette et la table l'affichent, le dé du tour dit le reste (`DeplacementHeros::bloqueParSolMeuble()`).
                    'enlise_sol' => (bool) ($etat?->enlise_sol ?? false),
                    // FOSSE LONGUE (*The Mage of the Mirror* p. 6) : le héros TOMBÉ DANS le trou — `null` hors de la fosse ;
                    // sinon la DÉCISION (le malus de dé de combat, le seuil de sortie) et le nom du trou. Sans elle, un
                    // héros immobile au fond d'une fosse n'est qu'une figurine dont rien ne dit la cause.
                    'dans_la_fosse' => MoteurFosseLongue::publier($etat),
                    // Réaction HORS TOUR en attente de décision (Dark Wings,
                    // Twisting Torrent). Exposée ici en plus du broadcast privé
                    // `.reaction.proposee` : une manette rechargée au mauvais
                    // moment perdrait sinon la proposition — et avec elle le
                    // pouvoir du joueur — sans qu'aucun écran ne le dise.
                    // ⚠ Sans `reprise` (l'action suspendue d'une Vision du futur : option,
                    // paramètres, jets) — `MoteurReactions::pourEtat()`.
                    'reaction_en_attente' => app(MoteurReactions::class)->pourEtat($etat?->reaction_en_attente),
                    // ORACLE (First Light, FL-Q p. 6, lot C) : deux états
                    // DURABLES du héros, pas de la quête — un compagnon
                    // maudit ou béni le reste d'une quête à l'autre, la table
                    // doit pouvoir le voir comme toute autre condition.
                    'benediction_oracle' => (bool) $p->benediction_oracle,
                    'malediction_oracle' => (bool) $p->malediction_oracle,
                    'conditions' => $this->conditionsHeros($p, $etat),
                    // FAVEURS DE HOPEKINS REST (chantier 1c, Wizards of
                    // Morcar, 2026-10-06) : don PONCTUEL durable, hors arbre
                    // de talents — « visible sur la fiche du héros » (brief).
                    // Forme publiée par le point de passage unique
                    // `FaveursHopekins::publier()` (cle, libelle, effet) — la
                    // même que `/moi`, pour que la table et la manette lisent
                    // une seule chose.
                    'faveurs' => FaveursHopekins::publier($p),
                    // CAPTIF PORTÉ (mode escorté) — `null` tant qu'il n'en
                    // porte aucun. `image_url` même source que `type:'captif'`/
                    // `type:'allie'` : un captif escorté n'a pas de figure
                    // propre, mais garde SON image, jamais celle du héros.
                    'captif_porte' => $porte === null ? null : [
                        'id' => $porte->id,
                        'nom' => $porte->mercenaire?->nom ?? 'Captif',
                        'image_url' => app(BibliothequeImages::class)
                            ->urlMercenaire($porte->mercenaire_id, $porte->mercenaire?->nom ?? 'Captif'),
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function monstres(Quete $quete): array
    {
        return $quete->instancesMonstres()
            ->where('etat', 'actif') // un monstre vaincu quitte le plateau (plus sur les cartes manette/table)
            ->where('revele', true) // les monstres dormants (salle non découverte) restent cachés
            ->with('monstre')
            ->orderBy('id')
            ->get()
            ->map(fn (InstanceMonstre $i) => [
                'type' => 'monstre',
                'id' => $i->id,
                'nom' => $i->nomAffiche(),
                // Type du CATALOGUE (bestiaire du guide) : le nom ci-dessus peut
                // être un habillage IA (« Écumeur des cryptes ») — nom_base permet
                // de relier le monstre à sa fiche du guide (mêmes stats).
                'nom_base' => $i->monstre->nom_base,
                // Ses CAPACITÉS, déjà dites (René, 2026-11-06 : l'Assassin frappait du coin et la fiche n'en disait
                // rien) — la même liste que le Guide et le livret (`LibellesCapacitesMonstre`).
                'capacites' => LibellesCapacitesMonstre::pour($i->monstre->capacites),
                // Portrait de boss dynamique si généré, sinon image du catalogue.
                'image_url' => app(BibliothequeImages::class)->urlMonstre($i->id, $i->monstre_id, $i->monstre->nom_base),
                // JETON de la figurine (livret, une tête dans un cercle) : forme et rotation décidées ici, dans `symboleDeMonstre()`.
                ...$this->symboleDeMonstre($i),
                'x' => $i->position_x,
                'y' => $i->position_y,
                // Emprise (3.9) : grandes figurines multi-cases (1×1 par défaut).
                'emprise' => $i->monstre->emprise(),
                'pv_body' => (int) $i->pv_body,
                // Max PROPRE à l'instance : boss adaptés à la taille du groupe + le
                // +1 PV élite (3.6) déjà intégré (repli catalogue pour lignes legacy).
                'pv_body_max' => $i->pvBodyMax(),
                // Dés effectifs (bonus élite inclus) : panneau de stats table (C3).
                'des_attaque' => $i->attaqueEffective(),
                'des_defense' => $i->defenseEffective(),
                'pv_mind' => (int) $i->pv_mind,
                'etat' => $i->etat,
                'elite' => (bool) $i->elite,
                // *Baguette d'Os* : cette créature combat POUR les héros ce
                // tour-ci. Publié parce qu'un effet automatique que rien
                // n'annonce est injouable — la table doit pouvoir la distinguer
                // d'un ennemi avant de lui taper dessus.
                'controle_par' => $i->controle_par === null ? null : (int) $i->controle_par,
                // MONSTER VS MONSTER (lot A9c) : le camp de la figure (`a` | `b`), `null` hors de ce mode.
                'camp_arene' => $i->camp_arene,
                'conditions' => $this->conditionsMonstre($i),
            ])
            ->values()
            ->all();
    }

    /**
     * Le JETON d'une figure, décidé ici et jamais dans le client : `symbole_url` (`null` sans fichier : le client garde
     * l'apparence d'aujourd'hui), `symbole_forme` (`ovale` pour une figure 1×2 au livret, `rond` sinon, `null` sans jeton),
     * et `symbole_rotation` (0|90 : le jeton ovale se couche quand la figure est posée verticale). Toujours présents.
     *
     * @return array{symbole_url: ?string, symbole_forme: ?string, symbole_rotation: int}
     */
    private function symboleDeMonstre(InstanceMonstre $i): array
    {
        $biblio = app(BibliothequeImages::class);
        $forme = $biblio->formeSymboleMonstre($i->monstre->nom_base);

        return [
            'symbole_url' => $biblio->urlSymboleMonstre($i->monstre->nom_base),
            'symbole_forme' => $forme,
            'symbole_rotation' => BibliothequeImages::rotationSymboleMonstre($forme, $i->monstre->emprise()),
        ];
    }

    /**
     * Conditions actives d'un héros (pivot personnage_conditions).
     *
     * @return list<array{nom: string, duree: int, description: string|null, source: string, effet_source: string|null}>
     */
    private function conditionsHeros(Personnage $personnage, ?EtatPersonnageQuete $etat = null): array
    {
        // MÉTAMORPHOSE (mode classique, lot E2 — G0052 q. 5) : un état de note, pas une condition du catalogue — publiée
        // dans la même liste pour que la fiche la montre, avec ce qu'elle fait en clair.
        $forme = \App\Partie\Classique\Metamorphose::de($personnage);
        $metamorphose = $forme === null ? [] : [[
            'nom' => 'Changé en '.$forme['en'],
            'duree' => 0,
            'description' => 'Une note de quête l\'a changé : il se bat avec les dés de la figure, ne peut pas dépasser '
                .(int) $forme['plafond'].' point(s) de Corps et ne lance aucun sort, jusqu\'à ce qu\'une note lui rende sa forme.',
            'source' => 'note:metamorphose',
            'effet_source' => 'dés de '.$forme['en'].', Corps '.(int) $forme['plafond'].' au plus, aucun sort',
        ]];

        return [...$metamorphose, ...$this->conditionsDuCatalogue($personnage, $etat)];
    }

    private function conditionsDuCatalogue(Personnage $personnage, ?EtatPersonnageQuete $etat): array
    {
        return $personnage->conditions()
            ->get()
            ->map(fn (Condition $c) => [
                'nom' => $c->nom,
                'duree' => (int) $c->pivot->duree,
                // CE QU'ELLE FAIT, en clair (catalogue `conditions.description`) :
                // « Vaporeux » et « Intangible » se posaient sans rien dire
                // (verdict Morcar, 2026-10-09 § 5). Le texte vient du catalogue,
                // jamais d'une table écrite côté client.
                'description' => $c->description,
                // D'OÙ elle vient (`sort:Courage`, `potion:Potion de rage`…).
                // ⚠ Sans elle, deux buffs très différents s'affichaient sous le
                // même nom : *Courage* (+2 dés d'attaque) et *Peau de Pierre*
                // (+1 de défense) portent tous deux la condition générique
                // « Renforcé », et un joueur voyait donc deux lignes identiques
                // sans pouvoir dire laquelle faisait quoi (constaté en partie
                // réelle le 2026-08-14). La source était en base depuis
                // toujours, elle n'était simplement pas remontée.
                // ⚠ Le suffixe `#{inventaire_id}` est retiré à la PUBLICATION :
                // il dit au moteur quel exemplaire a posé le buff (Lame Fantôme,
                // Longue épée de Fortune), et n'a aucun sens pour un joueur, qui
                // lisait « Cape des Ombres#221 » sur sa fiche. La sauvegarde, elle,
                // garde la source ENTIÈRE — c'est elle qui doit pouvoir restaurer.
                'source' => explode('#', (string) $c->pivot->source, 2)[0],
                // L'EFFET PRÉCIS de cette source, relu sur le sort ou l'objet (verdict
                // Jungle 2026-10-10 §3) : « Renforcé » est la condition par défaut de
                // tous les buffs, sa description reste générique et c'est ce champ qui
                // dit « +2 dés d'attaque » ou « +2 dés de défense ». `null` si rien à dire.
                // ⚠ *Mind Lock* : la source (`sort_dread:Verrou mental`) ne dit pas COMBIEN de tours il reste —
                // ce compte vit dans `etat_personnage_quete.verrou_mental`, et c'est le MOTEUR qui l'écrit
                // en clair (`VerrouMental::texte()`), jamais la manette qui le re-déduirait.
                'effet_source' => $c->nom === VerrouMental::CONDITION
                    ? app(VerrouMental::class)->texte($etat)
                    : app(MoteurSorts::class)->effetLisibleDeSource((string) $c->pivot->source),
            ])
            ->values()
            ->all();
    }

    /**
     * Conditions actives d'un monstre (habillage.conditions JSON).
     *
     * @return list<array{nom: string, duree: int}>
     */
    private function conditionsMonstre(InstanceMonstre $instance): array
    {
        $conditions = [];

        foreach ((array) data_get($instance->habillage, 'conditions', []) as $cle => $valeur) {
            if ($valeur) {
                $conditions[] = ['nom' => (string) $cle, 'duree' => 0];
            }
        }

        // États des sorts de Sorcier (Wizards of Morcar) : jetons d'ombre,
        // Marteau de la Ruine, Bouclier de protection, Lames aiguisées — publiés
        // sous leur libellé, DÉCIDÉS par le serveur (`MoteurDread::etiquettesDread()`).
        foreach (MoteurDread::etiquettesDread($instance) as $libelle) {
            $conditions[] = ['nom' => $libelle, 'duree' => 0];
        }

        return $conditions;
    }

    /**
     * Ordre du tour figé (C1) : héros par ordre d'initiative — chacun
     * immédiatement suivi de l'allié ou des alliés qu'il contrôle (chantier
     * 3a, 2026-10-04 : un allié joue DANS le tour de son héros, jamais une
     * phase à part) —, monstres après.
     *
     * @return list<array{entite: string, id: int, nom: string, a_joue: bool, tombe: bool, image_url: string}>
     */
    private function initiative(Groupe $groupe, Quete $quete): array
    {
        $etats = $quete->etatsPersonnages()->get()->keyBy('personnage_id');

        // ALLIÉ JOUÉ PAR SON JOUEUR (chantier 3a, 2026-10-04) : chaque allié
        // suit IMMÉDIATEMENT le héros qui le contrôle, jamais regroupés après
        // tous les héros — la barre doit montrer le MÊME ordre que
        // `OrdreDuTour::acteurActif()`, sans quoi elle raconterait un tour qui
        // n'est plus celui qu'on joue. `a_joue` est désormais le SIEN
        // (`groupe_mercenaires.a_joue`), pas un figement « en bloc » comme au
        // temps de la phase alliée automatique.
        $alliesParHeros = GroupeMercenaire::where('groupe_id', $groupe->id)
            ->where('etat', 'actif')
            ->whereNotNull('position_x')
            ->with('mercenaire')
            ->orderBy('id')
            ->get()
            ->groupBy('recruteur_personnage_id');

        $heros = collect();
        // QUI A LA MAIN, décidé par le serveur (`OrdreDuTour`, PR #2) : en campagne un seul acteur, en arène tout héros
        // libre de l'activation alternée (« the Challenger team activates any one hero », F9528 p. 12). La manette et
        // la table lisent ce drapeau ; elles ne re-dérivent plus l'acteur de l'ordre de la barre.
        $ordre = app(OrdreDuTour::class);
        $etatsListe = $quete->etatsPersonnages()->get();

        foreach ($groupe->personnages()
            ->wherePivot('actif', true)
            ->orderBy('groupe_personnages.ordre_initiative')
            ->get() as $p) {
            // Un héros SORTI du donjon (mode classique : il a quitté la quête par l'escalier ou la porte de sortie) n'a
            // plus de ligne d'état : il ne jouera plus. Vu à l'écran le 2026-11-14 — il restait dans la barre d'initiative
            // comme un héros qui n'a pas encore joué.
            if (! $etats->has($p->id)) {
                continue;
            }

            $heros->push([
                'entite' => 'heros',
                'id' => $p->id,
                'nom' => $p->nom,
                'a_joue' => (bool) ($etats->get($p->id)?->a_joue ?? false),
                // Un héros tombé est sauté par le moteur (verifierInitiative) :
                // le client en a besoin pour désigner le VRAI acteur courant.
                'tombe' => (bool) ($etats->get($p->id)?->tombe ?? false),
                'a_la_main' => ($ordre->acteurPour($groupe, (int) $p->id, $etatsListe)['type'] ?? null) === 'heros',
                // Portrait (2026-10-01) : le même que sa figurine sur la carte.
                'image_url' => app(BibliothequeImages::class)->urlHeros($p->id, $p->classe),
            ]);

            foreach ($alliesParHeros->get($p->id, collect()) as $allie) {
                $heros->push([
                    'entite' => 'allie',
                    'id' => $allie->id,
                    'nom' => $allie->mercenaire->nom,
                    'a_joue' => (bool) $allie->a_joue,
                    'tombe' => false,
                    'a_la_main' => $ordre->estSonTourAllie($groupe, (int) $allie->id, $etatsListe),
                    'image_url' => app(BibliothequeImages::class)->urlMercenaire($allie->mercenaire_id, $allie->mercenaire->nom),
                ]);
            }
        }

        $monstres = $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true) // les monstres dormants ne figurent pas dans l'initiative
            ->with('monstre')
            ->orderBy('id')
            ->get()
            ->map(fn (InstanceMonstre $i) => [
                'entite' => 'monstre',
                'id' => $i->id,
                'nom' => $i->nomAffiche(),
                'a_joue' => false, // les monstres jouent en bloc après les héros (C2)
                'tombe' => false,
                'a_la_main' => false,
                'image_url' => app(BibliothequeImages::class)->urlMonstre($i->id, $i->monstre_id, $i->monstre->nom_base),
            ]);

        return [...$heros->values()->all(), ...$monstres->values()->all()];
    }

    /**
     * @return array{texte: string, sequence: int}|null
     */
    private function derniereNarration(Groupe $groupe): ?array
    {
        $evenement = Evenement::query()
            ->where('groupe_id', $groupe->id)
            ->where('type', 'narration')
            ->orderByDesc('sequence')
            ->first(['payload', 'sequence']);

        if ($evenement === null) {
            return null;
        }

        $payload = $evenement->payload;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }

        if (! isset($payload['texte'])) {
            return null;
        }

        return ['texte' => $payload['texte'], 'sequence' => (int) $evenement->sequence];
    }

    /**
     * Annonce de FIN DE QUÊTE publiée au hub (entretien des mercenaires, faveur
     * de Hopekins Rest) : la dernière `systeme` de ce type, SEULEMENT si elle
     * appartient à la DERNIÈRE quête achevée. Sans cette garde, le hub relirait
     * indéfiniment la dernière annonce jamais écrite : une quête sans mercenaire
     * (donc sans entretien) afficherait encore l'entretien de la précédente.
     * La faveur reçoit son effet EN CLAIR au moment de publier
     * (`FaveursHopekins::effet()`), jamais figé dans le journal.
     *
     * @return array<string, mixed>|null
     */
    private function annonceDeQuete(Groupe $groupe, string $action, int|string|null $derniereQueteId): ?array
    {
        $annonce = $this->dernierEvenementSysteme($groupe, $action);
        $derniere = $derniereQueteId === null ? null : (int) $derniereQueteId;

        if ($annonce === null || $derniere === null || (int) ($annonce['quete_id'] ?? 0) !== $derniere) {
            return null;
        }

        if ($action === 'faveur_hopekins') {
            $annonce['faveur_effet'] = FaveursHopekins::effet((string) $annonce['faveur']);
        }

        return $annonce;
    }

    /**
     * Le TOUR de Hopekins Rest du hub (Wizards of Morcar, René 2026-10-16), décidé par le serveur, ou `null`
     * hors tour (`FaveursHopekins::tourDeHub()`). `visites` : ce que chaque héros a décidé à CE tour (journal
     * `visite_hopekins` : un lieu, ou `lieu: null` pour un refus, et ce que la faveur a fait) ; `en_attente` :
     * les héros actifs qui doivent encore choisir. Lu par la table et la manette (`AnnonceHub`).
     *
     * @return array{quete_id: int, visites: list<array<string, mixed>>, en_attente: list<array{personnage_id: int, personnage: string}>}|null
     */
    private function hopekinsHub(Groupe $groupe): ?array
    {
        $tour = FaveursHopekins::tourDeHub($groupe);

        if ($tour === null) {
            return null;
        }

        $visites = $this->evenementsSysteme($groupe, 'visite_hopekins', (int) $tour->id)
            ->map(fn (array $v) => [
                'personnage_id' => (int) $v['personnage_id'],
                'personnage' => (string) $v['personnage'],
                'lieu' => $v['lieu'] ?? null,
                'libelle' => isset($v['lieu']) ? FaveursHopekins::LIBELLES[$v['lieu']] : null,
                'effet' => isset($v['lieu']) ? FaveursHopekins::effet((string) $v['lieu']) : null,
                'detail' => $v['detail'] ?? null,
            ])
            ->values()
            ->all();

        // Les héros ENTIERS (et non une projection) : `visiteOuverte()` lit leur classe pour le répertoire.
        $enAttente = $groupe->personnages()
            ->wherePivot('actif', true)
            ->orderBy('groupe_personnages.ordre_initiative')
            ->get()
            ->filter(fn (Personnage $p) => FaveursHopekins::visiteOuverte($groupe, $p) !== null)
            ->map(fn (Personnage $p) => ['personnage_id' => (int) $p->id, 'personnage' => (string) $p->nom])
            ->values()
            ->all();

        return ['quete_id' => (int) $tour->id, 'visites' => $visites, 'en_attente' => $enAttente];
    }

    /**
     * Tous les événements `systeme` de ce groupe dont `payload.action === $action` ET `payload.quete_id ===
     * $queteId`, dans l'ordre du journal — le pendant de `dernierEvenementSysteme()` pour une annonce qui
     * vaut pour plusieurs héros d'un même tour.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function evenementsSysteme(Groupe $groupe, string $action, int $queteId): Collection
    {
        return Evenement::query()
            ->where('groupe_id', $groupe->id)
            ->where('type', 'systeme')
            ->orderBy('sequence')
            ->get(['payload'])
            ->map(function (Evenement $e) {
                $payload = $e->payload;

                return is_string($payload) ? json_decode($payload, true) : $payload;
            })
            ->filter(fn ($payload) => is_array($payload)
                && ($payload['action'] ?? null) === $action
                && (int) ($payload['quete_id'] ?? 0) === $queteId)
            ->values();
    }

    /**
     * Dernier événement `systeme` de ce groupe dont `payload.action === $action`
     * — même patron que `derniereNarration()`. Toujours la PLUS RÉCENTE : appelé
     * par `annonceDeQuete()`, qui en décide la validité.
     *
     * @return array<string, mixed>|null
     */
    private function dernierEvenementSysteme(Groupe $groupe, string $action): ?array
    {
        $evenement = Evenement::query()
            ->where('groupe_id', $groupe->id)
            ->where('type', 'systeme')
            ->orderByDesc('sequence')
            ->get(['payload', 'sequence'])
            ->first(function (Evenement $e) use ($action) {
                $payload = $e->payload;
                if (is_string($payload)) {
                    $payload = json_decode($payload, true);
                }

                return ($payload['action'] ?? null) === $action;
            });

        if ($evenement === null) {
            return null;
        }

        $payload = $evenement->payload;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }

        return [...$payload, 'sequence' => (int) $evenement->sequence];
    }
}
