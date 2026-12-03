<?php

declare(strict_types=1);

namespace App\Partie;

use App\Engine\Deplacement;
use App\Engine\Des\LanceurDes;
use App\Engine\MotsClesEquipement;
use App\Engine\MotsClesSort;
use App\Engine\ResultatDeplacement;
use App\Events\SceneTable;
use App\Models\Carte;
use App\Models\EtatPersonnageQuete;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\GroupeMercenaire;
use App\Models\InstanceMonstre;
use App\Models\Inventaire;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Marche\CapaciteSac;
use App\Partie\Votes\VoteGroupe;
use App\Support\Journal;
use Illuminate\Support\Facades\Log;

/**
 * Menu générique construit PAR LE MOTEUR depuis l'état exact — repli garanti
 * de la boucle de jeu (contrat : « l'API ne dépend jamais du LLM »).
 *
 * En quête : Se déplacer / Attaquer (UN bouton, cibles légales jointes) /
 * Désamorcer / Franchir (un bouton par piège DÉTECTÉ adjacent, doc 10 §4) /
 * Lancer un sort / Lire un parchemin / Utiliser un objet — TROIS options qui
 * portent chacune la LISTE de leurs sous-choix, cibles légales jointes par
 * entrée (2026-09-01 : un bouton par sort faisait un menu de quatorze options
 * là où le doc 13 §3.1 en veut deux à cinq) / Se concentrer
 * (magicien, nœud Concentration — doc 02, MoteurSorts) / Fouiller (jet de
 * Mind 1) / Attendre. Au hub : options d'attente neutres.
 * Toutes les options sont exécutables telles quelles par ResolveurTour.
 */
final class MenuMoteur
{
    /**
     * Jet de déplacement à partir duquel l'Évanescence se rompt (décision de
     * René, 2026-08-12) : le plateau lit 9+ sur 2 dés rouges — un peu plus
     * d'une chance sur quatre — et nous 5+ sur notre unique d6, soit une sur
     * trois. C'est l'approximation la plus proche que permet un seul dé.
     */
    private const RUPTURE_EVANESCENCE = 5;

    /** Mode classique : deux dés rouges, la règle du livret — « 9, 10, 11, or 12 » rompt l'Évanescence. */
    private const RUPTURE_EVANESCENCE_CLASSIQUE = 9;

    public function __construct(
        private readonly MoteurPieges $pieges,
        private readonly MoteurPortes $portes,
        private readonly MoteurMobilier $mobilier,
        private readonly MoteurEpreuves $epreuves,
        private readonly MoteurSorts $sorts,
        private readonly LanceurDes $des,
        private readonly Equipement $equipement,
        private readonly MoteurCharges $charges,
        private readonly CapacitesInnees $capacites,
        private readonly Talents $talents,
        private readonly StylesElementaires $styles,
        private readonly OrdreDuTour $ordreDuTour,
        private readonly SceneDeTable $scenes,
        private readonly FaveursHopekins $faveurs,
        private readonly ApprocheAllie $approche,
        private readonly DeplacementHeros $deplacement,
        private readonly SauteTourMonstre $sauteTour,
        private readonly TirTraversant $tirTraversant,
    ) {}

    /**
     * Cases de `carte.grille['glace']` (Mur de Glace, plan glace phase 2)
     * ADJACENTES (orthogonal) à (x, y) — même patron que
     * `MoteurPortes::leviersAdjacents()`. Couche DÉDIÉE, distincte du
     * catalogue `terrains` : posée en cours de quête par
     * `MoteurDread::sortDreadMurDeGlace()`, jamais par
     * `AssembleurCarte::placerTerrains()`.
     *
     * @return list<array{x: int, y: int}>
     */
    private function glaceAdjacente(Carte $carte, int $x, int $y): array
    {
        $adjacentes = [];

        foreach ((array) ($carte->grille['glace'] ?? []) as $cellule) {
            if (Grille::sontAdjacentes((int) $cellule['x'], (int) $cellule['y'], $x, $y, carte: $carte)) {
                $adjacentes[] = ['x' => (int) $cellule['x'], 'y' => (int) $cellule['y']];
            }
        }

        return $adjacentes;
    }

    /**
     * Monstres qu'un héros peut tenter de REPOUSSER d'une case (2026-08-24).
     *
     * Conditions cumulées, et chacune évite une option morte :
     *  - le monstre est RÉVÉLÉ et actif — on ne bouscule pas ce qu'on ne voit pas ;
     *  - il est au CONTACT (orthogonal) du héros ;
     *  - ce héros ne l'a pas déjà tenté (`habillage.repousse_par`, une tentative
     *    par héros comme la fouille) ;
     *  - la case de recul est libre POUR TOUTE L'EMPRISE de la figure — une
     *    gargouille de 2×2 a besoin de quatre cases, et proposer une poussée
     *    que le résolveur refusera est exactement ce que le projet interdit.
     *
     * @return list<array{instance_id: int, nom: string, difficulte: int}>
     */
    private function ciblesRepoussables(Quete $quete, Personnage $personnage, int $px, int $py): array
    {
        $cibles = [];

        foreach ($quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)->with('monstre')->get() as $instance) {
            if ($instance->position_x === null) {
                continue;
            }

            // Contact par TOUTE l'emprise (un 4×4 se touche par chacune de ses cases). Une figure IMMOBILE ne se
            // repousse pas : elle reste là où on l'a posée jusqu'à ce qu'on la détruise (`carte-donjon.md` §2.12 quater).
            if ($instance->monstre->estImmobile() || ! $instance->touche($px, $py)) {
                continue;
            }

            $deja = array_map('intval', (array) data_get($instance->habillage, 'repousse_par', []));

            if (in_array((int) $personnage->id, $deja, true)) {
                continue;
            }

            // Recul : le prolongement de l'axe héros → monstre, libre pour toute l'emprise.
            // UN seul prédicat, `Poussee::reculLibre()`, que le résolveur relit avant de
            // déplacer la figure (2026-10-17).
            if (! Poussee::reculLibre($quete, $instance, $px, $py)) {
                continue;
            }

            $cibles[] = [
                'instance_id' => (int) $instance->id,
                'nom' => $instance->nomAffiche(),
                'difficulte' => DifficulteBody::plafonnee($quete, (int) $instance->monstre->pv_body),
            ];
        }

        return $cibles;
    }

    /**
     * Déplacement du tour : lance le d6 (base + 1d6, doc 03 §3) la PREMIÈRE fois
     * du tour et mémorise le total sur l'état (réutilisé pour les régénérations
     * de menu et la résolution). Rien n'est relancé si déjà fixé.
     *
     * @return array{base: int, de: int|null, total: int}
     */
    /**
     * Un héros en (hx,hy) est-il au contact de l'instance, en tenant compte de
     * l'emprise des grandes figurines (3.9) ? Le contact vaut dès que le héros
     * jouxte n'importe quelle case de l'emprise.
     *
     * `$diagonale` élargit le voisinage de 4 à 8 cases pour les ARMES LONGUES
     * (Bâton, Épée longue). L'asymétrie est voulue et canonique : le héros à
     * l'arme longue frappe en diagonale, mais le monstre ne riposte JAMAIS en
     * diagonale — le livret qualifie cette case de « safe » (livret de règles
     * p. 14, cf. reference/16_armurerie.md §6.2). D'où le défaut à `false` :
     * tous les appels côté monstre restent orthogonaux.
     *
     * ⚠ `ResolveurTour::heroAuContact()` porte la MÊME règle et doit rester en
     * phase — le menu propose, le résolveur revalide.
     */
    /**
     * MODE CLASSIQUE (lot H1c) : aucune de ces cases n'est-elle au contact d'un monstre ACTIF ? Lu par le menu et par
     * `ResolveurTour::resoudreRelever()` — « so long as neither hero is adjacent to a monster » (F9907 p. 8).
     *
     * @param  list<array{x: int, y: int}>  $cases
     */
    public static function aucunMonstreAuContact(Quete $quete, array $cases): bool
    {
        foreach ($quete->instancesMonstres()->where('etat', 'actif')->whereNotNull('position_x')->with('monstre')->get() as $instance) {
            foreach ($cases as $case) {
                if (self::monstreAuContact($instance, $case['x'], $case['y'])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * MODE CLASSIQUE (lot H1c) : les potions de SOIN (Body) du sac de `$donneur` que `$buveur` peut boire — la classe
     * suit qui BOIT, comme pour toute potion tendue à un voisin. Lu par le menu et par le résolveur.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Inventaire>
     */
    public static function potionsDeSoin(Personnage $donneur, Personnage $buveur, Equipement $equipement): \Illuminate\Support\Collection
    {
        return $donneur->inventaire()->with('objet')->get()
            ->filter(fn ($ligne) => $ligne->objet !== null
                && $ligne->objet->categorie === 'consommable'
                && (isset($ligne->objet->effet['soin_pv_body']) || isset($ligne->objet->effet['soin_pv_body_de']))
                && $equipement->estAccessible($buveur, $ligne->objet))
            ->values();
    }

    /**
     * La figure touche-t-elle la case du héros ? C'est `InstanceMonstre::touche()` — son emprise entière, la carte de SA
     * quête (un mur en arête coupe le contact, lot X1, 2026-11-17). Ce n'était plus qu'une seconde copie de la même
     * boucle sur l'emprise, qui ne lisait pas les murs : elle délègue désormais.
     */
    private static function monstreAuContact(InstanceMonstre $instance, int $hx, int $hy, bool $diagonale = false): bool
    {
        return $instance->touche($hx, $hy, $diagonale);
    }

    /**
     * Cibles légales d'UNE arme donnée (`null` = à mains nues), séparées en
     * « attaquer » et « lancer ».
     *
     * Extrait du bloc d'action le 2026-08-12, parce que le dual-wielding en
     * demande une passe par arme : la portée, les diagonales et le jet sont des
     * propriétés de l'ARME, pas du héros.
     *
     * ⚠ `parametres.cibles` est la LISTE BLANCHE : c'était l'identifiant
     * d'option qui portait la légalité de la cible, et le contrôleur la validait
     * en validant l'option. `ResolveurTour` vérifie donc l'appartenance, sinon
     * on pourrait viser n'importe quel monstre de la quête, hors portée et hors
     * ligne de vue.
     *
     * @return array{attaquer: list<array<string, mixed>>, lancer: list<array<string, mixed>>}
     */
    private function ciblesPourArme(Quete $quete, EtatPersonnageQuete $etat, Personnage $personnage, ?Objet $arme): array
    {
        // Arme longue (Bâton, Épée longue) : frappe aussi en DIAGONALE, sans
        // pénalité — « the attack is made and defended normally »
        // (reference/16_armurerie.md §6.2, livret de règles p. 14).
        $diagonale = (bool) ($arme?->effet['attaque_diagonale'] ?? false);
        $aDistanceArme = ($arme?->effet['portee'] ?? null) === 'distance';
        // Arme JETABLE (dague, hachette) : elle vise aussi à distance, mais
        // quitte la main du héros — d'où une option distincte.
        $jetable = (bool) ($arme?->effet['jetable'] ?? false);

        $ombre = app(MoteurOmbre::class);

        $actives = $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true) // dormant (salle non découverte) = non ciblable (aligné sur ResolveurTour)
            ->with('monstre')
            ->orderBy('id')
            ->get()
            // VOILE D'OMBRE (*Cloak of Shadows*) : « heroes and monsters on the tile
            // may not … be attacked » — le monstre sous le voile n'est une cible
            // d'aucune arme. Même prédicat que `ResolveurTour::frapper()`.
            ->reject(fn (InstanceMonstre $i) => $ombre->contientMonstre($quete, $i))
            // PASSIF INTOUCHABLE (Kellar's Keep lot C) : une figure qu'on ne peut pas encore blesser n'est la cible d'aucune arme.
            ->reject(fn (InstanceMonstre $i) => app(MoteurDormants::class)->estIntouchable($i))
            // TERROR (Magrian) : intouchable pour le héros dont c'est le tour — le même prédicat que `ResolveurTour::frapper()`.
            ->reject(fn (InstanceMonstre $i) => app(MoteurSorts::class)->terrorisePour($i, $personnage))
            ->values();

        $adjacents = $actives->filter(fn (InstanceMonstre $i) => $i->position_x !== null
            && self::monstreAuContact($i, (int) $etat->position_x, (int) $etat->position_y, $diagonale));
        $idsAdjacents = $adjacents->pluck('id')->all();

        // `inutilisable_adjacent` (Arbalète, arcs, Fronde, Dague de jet magique) :
        // « cannot be used on an adjacent target ». L'ARME ne tire pas au contact, mais le
        // héros n'est pas désarmé pour autant : il FRAPPE À MAINS NUES (René, 2026-10-15).
        // Les cibles au contact restent donc sur la liste blanche, marquées par le serveur
        // (`mains_nues`, `des_attaque`, `indication`), et le résolveur applique le même
        // prédicat (`Objet::interditAuContact()`, au point de passage `frapper()`).
        // ⚠ On garde `$idsAdjacents` entier : un monstre au contact n'est pas pour
        // autant une cible « à distance ».
        $interditAuContact = $arme?->interditAuContact() ?? false;
        $visablesAuContact = $adjacents;
        $desMainsNues = $interditAuContact ? $this->equipement->desAttaqueAvec($personnage, null) : 0;

        // Tir à distance (Arbalète, Tir précis) : monstres HORS contact mais en
        // ligne de vue dégagée, si l'arme porte.
        $aDistance = collect();

        // GRÉSIL AVEUGLANT : « can only attack […] adjacent enemies » — aucune cible
        // lointaine n'est offerte (le résolveur refuse tir et lancer au même titre).
        if (($aDistanceArme || $jetable) && ! $this->sorts->tirInterdit($personnage)) {
            $grille = FabriqueGrille::pour($quete, exceptPersonnageId: $personnage->id);
            // FAVEUR « Deadeye » (Hopekins Rest) : les figures ne bloquent
            // plus la ligne de vue de CE héros pour viser.
            $figuresBloquent = $this->faveurs->figuresBloquentPour($personnage);
            // Visée d'une figure : UNE de ses cases suffit (`ligneDeVueEmprise()`), un 4×4 se voit par son bord.
            $aDistance = $actives->filter(fn (InstanceMonstre $i) => $i->position_x !== null
                && ! in_array($i->id, $idsAdjacents, true)
                && $grille->ligneDeVueEmprise(
                    (int) $etat->position_x, (int) $etat->position_y,
                    (int) $i->position_x, (int) $i->position_y,
                    $i->monstre->emprise()['l'], $i->monstre->emprise()['h'],
                    figuresBloquent: $figuresBloquent,
                ));
        }

        $idsADistance = $aDistance->pluck('id')->all();
        $cibles = ['attaquer' => [], 'lancer' => []];

        foreach ($visablesAuContact->concat($aDistance) as $instance) {
            $aPortee = in_array($instance->id, $idsADistance, true);
            // Une arme JETABLE visée HORS contact part TOUJOURS par `lancer` — et
            // se perd — qu'elle soit aussi une arme de tir (`portee: distance`,
            // la Dague de jet magique) ou non (Dague, Hachette). Elle passait
            // sous `attaquer` dès qu'elle portait les deux clés : le résolveur
            // ne la supprimait jamais, et on la relançait sans fin.
            $lance = $jetable && $aPortee;

            $cibles[$lance ? 'lancer' : 'attaquer'][] = [
                'id' => $instance->id,
                'type' => 'monstre',
                'nom' => $instance->nomAffiche(),
                // Rappel du TYPE du catalogue quand le nom est un habillage
                // IA → le joueur retrouve la fiche du bestiaire (guide).
                'nom_base' => $instance->monstre->nom_base,
                'distance' => $aPortee,
            ] + (! $aPortee && $interditAuContact ? [
                // Arme qui refuse le contact : ce coup-ci part à MAINS NUES. Décision et phrase
                // publiées par le serveur — la manette n'a rien à re-déduire, et le `des_attaque`
                // de l'entrée d'arme (celui du tir) ne vaut pas pour cette cible.
                'mains_nues' => true,
                'des_attaque' => $desMainsNues,
                'indication' => "à mains nues ({$desMainsNues} dé".($desMainsNues > 1 ? 's' : '').')',
            ] : []);
        }

        return $cibles;
    }

    /**
     * Directions de rayon qui touchent AU MOINS un ennemi, avec leur compte —
     * *Esprit Ardent*. Un rayon lancé dans le vide serait un Style du Feu
     * dépensé pour rien, et le Feu ne s'ouvre qu'une fois par combat.
     *
     * ⚠ La ligne est calculée par `Rayon`, comme chez le résolveur : ce cadran
     * de visée la marchait pour son compte, et il annonçait donc des ennemis
     * que le résolveur pouvait ne pas frapper au premier ajustement.
     *
     * @return array<string, int>
     */
    private function directionsDeRayon(Quete $quete, EtatPersonnageQuete $etat): array
    {
        $cadran = Rayon::cadran($quete, (int) $etat->position_x, (int) $etat->position_y);

        return array_map(
            static fn (array $vise) => $vise['monstres'],
            array_filter($cadran, static fn (array $vise) => $vise['monstres'] > 0),
        );
    }

    /**
     * « Fouiller — trésor » offerte ? Le héros doit être dans une SALLE (pas un
     * couloir) « vide » — aucun monstre actif révélé à l'intérieur — qui n'a pas
     * déjà été fouillée pour son trésor (une fouille par salle, doc 14 §3.2).
     */
    /**
     * L'option UNIQUE « Utiliser un objet » et la liste de ses consommables
     * (René, 2026-09-01) : potions et matériel dans la même entrée de menu.
     *
     * ⚠ Le CRÉNEAU dépend de l'objet, pas du type d'option. L'eau bénite
     * s'emploie « instead of attacking » (donc elle coûte l'action), les
     * chausse-trappes « no action required » et une potion se boit sans rien
     * dépenser. `creneauOption()` tranche sur le TYPE : il ne peut donc plus
     * décider seul pour une liste mixte. L'option porte `objet_libre`, et
     * `resoudreUsageObjet()` dépense l'action lui-même quand l'objet choisi
     * l'exige. Chaque ligne affiche son coût.
     *
     * ⚠ La liste se construit d'après les créneaux RESTANTS : un héros qui a
     * agi n'y trouve plus que le gratuit. La liste est la liste blanche, elle
     * ne doit jamais contenir ce que le résolveur refusera.
     *
     * ⚠ On FILTRE les potions d'une autre classe, on ne les badge pas — patron
     * de `MoteurReactions::soinsDisponibles()` : proposer ce que la résolution
     * refusera est pire que ne rien proposer. (`/moi` continue de badger, lui :
     * un héros a le droit de PORTER la potion d'un compagnon.)
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Cibles légales d'un objet ACTIVABLE, selon son `effet.cible`.
     *
     * Rend `['cibles' => …]` à fusionner dans l'entrée, ou `[]` pour un objet
     * qui ne vise personne — c'est ce qui fait qu'une Cape des Ombres part du
     * deuxième niveau du menu quand le Sceptre en ouvre un troisième
     * (« la profondeur suit la donnée », doc 13 §3.1).
     *
     * ⚠ LIGNE DE VUE exigée dans les deux cas, comme pour les sorts : « nécessaire
     * pour lancer un sort ou observer une cible » (LR p. 14). Saupoudrer de la
     * poudre sur un compagnon à travers un mur n'aurait pas plus de sens que de
     * le soigner.
     *
     * @return array<string, mixed>
     */
    /**
     * Y a-t-il, dans la salle du héros, une créature que cet artefact peut
     * enrôler ? — *Baguette d'Os* : « all skeletons in one room ».
     *
     * ⚠ La salle, et non la ligne de vue : c'est le texte de la carte, et la
     * différence est réelle — un couloir voit loin.
     *
     * ⚠ La famille se lit sur `monstres.nom_base`, le nom de CATALOGUE, jamais
     * celui que l'IA a donné à la créature : une baguette qui cesse de
     * reconnaître un squelette parce que la quête a été narrée serait le défaut
     * que l'Eau bénite et la Lame des Esprits ont déjà coûté.
     */
    private function sbiresCommandables(Quete $quete, Objet $objet, int $px, int $py): bool
    {
        $nomBase = mb_strtolower((string) data_get(
            $objet->effet, MotsClesEquipement::CONTROLE_MONSTRES.'.nom_base', '',
        ));

        $salles = (array) data_get($quete->carte?->grille, 'salles', []);
        $salle = Salles::indexDe($salles, $px, $py);

        if ($salle === null || $nomBase === '') {
            return false;
        }

        return $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
            ->whereNull('controle_par')
            ->with('monstre')->get()
            ->contains(fn (InstanceMonstre $i) => $i->position_x !== null
                && mb_strtolower((string) $i->monstre?->nom_base) === $nomBase
                && Salles::indexDe($salles, (int) $i->position_x, (int) $i->position_y) === $salle);
    }

    private function ciblesObjet(
        Quete $quete,
        Personnage $personnage,
        string $cible,
        bool $tombeAdmis = false,
        ?Objet $objet = null,
    ): array {
        if ($cible === MotsClesSort::CIBLE_SOI) {
            return [];
        }

        $etat = $quete->etatsPersonnages()->where('personnage_id', $personnage->id)->first();

        if ($etat === null || $etat->position_x === null) {
            return [];
        }

        $grille = FabriqueGrille::pour($quete);
        // FAVEUR « Deadeye » (Hopekins Rest) : voir ciblesPourArme() plus haut.
        $figuresBloquent = $this->faveurs->figuresBloquentPour($personnage);
        $vue = fn (?int $x, ?int $y): bool => $x !== null && $grille->ligneDeVue(
            (int) $etat->position_x, (int) $etat->position_y, (int) $x, (int) $y, figuresBloquent: $figuresBloquent,
        );

        if ($cible === MotsClesSort::CIBLE_MONSTRE) {
            // Une figure est visée dès qu'UNE de ses cases est en vue (son emprise entière, pas l'ancre seule).
            $cibles = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
                ->with('monstre')->get()
                ->filter(fn (InstanceMonstre $i) => $i->position_x !== null && $grille->ligneDeVueEmprise(
                    (int) $etat->position_x, (int) $etat->position_y, (int) $i->position_x, (int) $i->position_y,
                    $i->monstre->emprise()['l'], $i->monstre->emprise()['h'], figuresBloquent: $figuresBloquent,
                ))
                ->map(fn (InstanceMonstre $i) => ['id' => $i->id, 'type' => 'monstre', 'nom' => $i->nomAffiche()])
                ->values()->all();

            return $cibles === [] ? [] : ['cibles' => $cibles];
        }

        // ⚠ LA RESTRICTION DE CLASSE SUIT LA CIBLE, jamais le porteur qui
        // sort l'objet de son sac (René, 2026-09-11) : « le menu n'offre
        // jamais ce que le résolveur va refuser » (règle dure du projet), et
        // c'est `MoteurPotions::boire()` qui refusera si le DESTINATAIRE
        // n'a pas la classe requise — un magicien peut très bien PORTER une
        // Potion de rage guerrière réservée au Barbare (`/moi` la badge déjà
        // ainsi), il ne peut simplement pas la boire lui-même, ni la faire
        // boire à un voisin qui ne l'est pas davantage.
        // MODE CLASSIQUE (René, 2026-11-19) : une potion qui ne réparerait rien chez CE destinataire ne lui est pas
        // tendue — `MoteurPotions::sansEffet()`, le prédicat que `boire()` relit (toujours faux hors classique).
        $accessible = fn (?Personnage $candidat): bool => $candidat !== null
            && ($objet === null || ($this->equipement->estAccessible($candidat, $objet)
                && ! app(MoteurPotions::class)->sansEffet($candidat, (array) $objet->effet)));

        // `heros_adjacent` — le porteur OU un héros ORTHOGONALEMENT adjacent
        // (`Grille::sontAdjacentes()`, `$diagonales` par défaut à `false` —
        // même convention que `ResolveurTour::resoudreRelever()`). Distinct
        // de `heros` : pas toute la ligne de vue, seulement le contact.
        if ($cible === MotsClesSort::CIBLE_HEROS_ADJACENT) {
            $requete = $quete->etatsPersonnages()->with('personnage');

            if (! $tombeAdmis) {
                $requete->where('tombe', false);
            }

            // Un héros sous forme de loup n'accepte rien (F7539 p. 10) : ni potion, ni don.
            $cibles = $requete->get()
                ->filter(fn (EtatPersonnageQuete $e) => $e->personnage !== null && $e->position_x !== null
                    && ($e->personnage_id === $personnage->id || $grille->sontAdjacentes(
                        (int) $etat->position_x, (int) $etat->position_y,
                        (int) $e->position_x, (int) $e->position_y,
                    carte: $quete->carte,
                ))
                    && ($e->personnage_id === $personnage->id || ! MaledictionLoupGarou::estEnLoup($e->personnage))
                    && $accessible($e->personnage))
                ->map(fn (EtatPersonnageQuete $e) => [
                    'id' => $e->personnage_id, 'type' => 'heros', 'nom' => $e->personnage->nom,
                ])->values()->all();

            return $cibles === [] ? [] : ['cibles' => $cibles];
        }

        // `heros` — le lanceur COMPRIS : il se voit toujours lui-même.
        //
        // ⚠ `$tombeAdmis` existe pour l'Élixir de Vie, seul artefact dont la
        // cible EST un héros à terre (« brings a dead hero back to life »).
        // Partout ailleurs un héros tombé n'est pas une cible légale, et
        // l'offrir serait proposer un soin que le résolveur refuserait.
        $requete = $quete->etatsPersonnages()->with('personnage');

        if (! $tombeAdmis) {
            $requete->where('tombe', false);
        }

        $cibles = $requete->get()
            ->filter(fn (EtatPersonnageQuete $e) => $e->personnage !== null
                && ($e->personnage_id === $personnage->id || $vue($e->position_x, $e->position_y))
                && ($e->personnage_id === $personnage->id || ! MaledictionLoupGarou::estEnLoup($e->personnage))
                && $accessible($e->personnage))
            ->map(fn (EtatPersonnageQuete $e) => [
                'id' => $e->personnage_id, 'type' => 'heros', 'nom' => $e->personnage->nom,
            ])->values()->all();

        return $cibles === [] ? [] : ['cibles' => $cibles];
    }

    private function objetsDeMateriel(
        Quete $quete,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        int $px,
        int $py,
        bool $aAgi,
    ): array {
        $entrees = [];
        $grille = null;
        $equipement = $this->equipement;
        $charges = $this->charges;

        foreach ($personnage->inventaire()->with('objet')->orderBy('id')->get() as $ligne) {
            $objet = $ligne->objet;
            $effet = (array) ($objet?->effet ?? []);

            if ($objet === null) {
                continue;
            }

            if (! empty($effet['pose_chausse_trappes'])) {
                $entrees[] = [
                    'cle' => "objet:{$ligne->id}",
                    'inventaire_id' => $ligne->id,
                    'nom' => $objet->nom,
                    'detail' => 'Semer des chausse-trappes',
                    'cout' => 'gratuit',
                    'quantite' => (int) $ligne->quantite,
                ];
            }

            // COR DES HEARTHKIN (First Light, FL-Q p. 6) : « each hero places
            // a Hearthkin Skeleton […] ». Une action, aucune cible — tous les
            // héros debout de la quête en profitent d'un seul geste.
            if (! empty($effet['invoque_squelettes_hearthkin'])) {
                $entrees[] = [
                    'cle' => "objet:{$ligne->id}",
                    'inventaire_id' => $ligne->id,
                    'nom' => $objet->nom,
                    'detail' => 'Souffler dans le cor — un Squelette Hearthkin par héros',
                    'cout' => 'action',
                    'quantite' => (int) $ligne->quantite,
                ];
            }

            if (! empty($effet['enfume_monstre_adjacent'])) {
                $cibles = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
                    ->with('monstre')->get()
                    ->filter(fn (InstanceMonstre $i) => self::monstreAuContact($i, $px, $py))
                    ->map(fn (InstanceMonstre $i) => ['id' => $i->id, 'type' => 'monstre', 'nom' => $i->nomAffiche()])
                    ->values()->all();

                if ($cibles !== []) {
                    $entrees[] = [
                        'cle' => "objet:{$ligne->id}",
                        'inventaire_id' => $ligne->id,
                        'nom' => $objet->nom,
                        'detail' => 'Enfume un monstre au contact',
                        'cout' => 'gratuit',
                        'quantite' => (int) $ligne->quantite,
                        'cibles' => $cibles,
                    ];
                }
            }

            // « Instead of attacking » : l'eau bénite coûte l'action. Elle quitte la liste
            // dès que le héros a agi par le filtre de FIN de liste (coût `action`, `$aAgi`).
            if (! empty($effet['tue_creatures'])) {
                $noms = array_map('mb_strtolower', array_map('strval', (array) $effet['tue_creatures']));
                $grille ??= FabriqueGrille::pour($quete);

                $cibles = $quete->instancesMonstres()->where('etat', 'actif')->where('revele', true)
                    ->with('monstre')->get()
                    ->filter(fn (InstanceMonstre $i) => $i->position_x !== null
                        && in_array(mb_strtolower((string) $i->monstre?->nom_base), $noms, true)
                        && $grille->ligneDeVueEmprise($px, $py, (int) $i->position_x, (int) $i->position_y,
                            $i->monstre->emprise()['l'], $i->monstre->emprise()['h']))
                    ->map(fn (InstanceMonstre $i) => ['id' => $i->id, 'type' => 'monstre', 'nom' => $i->nomAffiche()])
                    ->values()->all();

                if ($cibles !== []) {
                    $entrees[] = [
                        'cle' => "objet:{$ligne->id}",
                        'inventaire_id' => $ligne->id,
                        'nom' => $objet->nom,
                        'detail' => "Asperger d'eau bénite — au lieu d'attaquer",
                        'cout' => 'action',
                        'quantite' => (int) $ligne->quantite,
                        'cibles' => $cibles,
                    ];
                }
            }

            // ARTEFACTS ACTIVABLES (2026-09-03) — Poudre d'Invisibilité, Cape
            // des Ombres, Sceptre de Télékinésie. Ils entrent dans la MÊME
            // liste que les potions, parce que c'est la même question pour le
            // joueur : « qu'est-ce que j'utilise ? ». Ce qui les distingue est
            // qu'ils ne sont pas des consommables — la Cape se porte, le
            // Sceptre aussi — et qu'ils VISENT.
            //
            // ⚠ La CHARGE est le garde-fou : « once per quest » est rendu par
            // `charges: 1`, remis à neuf entre deux quêtes. Sans le filtre sur
            // `disponible()`, l'option resterait offerte une fois la charge
            // épuisée et le résolveur répondrait non — l'anti-patron que le
            // projet traque partout.
            // ⚠ `utilisable()` et non `disponible()` : il pose LES DEUX questions,
            // les charges ET la fenêtre « une fois par quête ». Interroger la
            // seule charge laissait l'option debout après usage — un bouton qui
            // répond toujours non, l'anti-patron que le projet traque.
            if (! empty($objet->effet['activable']) && $charges->utilisable($ligne, $etat)
                && $equipement->estAccessible($personnage, $objet)) {
                // ⚠ La *Baguette d'Os* n'a rien à enrôler dans une salle sans
                // squelette : l'option disparaît plutôt que de rester un bouton
                // qui répond non. Elle ne VISE personne — elle fait passer de
                // camp les créatures présentes —, d'où une simple présence à
                // vérifier et aucune liste de cibles.
                if (! empty($objet->effet[MotsClesEquipement::CONTROLE_MONSTRES])
                    && ! $this->sbiresCommandables($quete, $objet, $px, $py)) {
                    continue;
                }

                // FANGWARDEN ARMLET : dormant, ou aucune case libre près du héros
                // → l'option disparaît plutôt que de répondre non (même prédicat
                // que le résolveur, `AlliesInvoques::refus()`).
                $appel = ! empty($objet->effet[MotsClesEquipement::APPELLE_ALLIE]);

                if ($appel && app(AlliesInvoques::class)->refus($quete, $personnage, $ligne, (array) $objet->effet) !== null) {
                    continue;
                }

                $entrees[] = [
                    'cle' => "objet:{$ligne->id}",
                    'inventaire_id' => $ligne->id,
                    'nom' => $objet->nom,
                    'detail' => $appel ? 'Appeler l\'allié' : 'Activer',
                    'cout' => (string) ($objet->effet['cout'] ?? 'action'),
                    'quantite' => (int) $ligne->quantite,
                    // ⚠ Ce que la pièce fait, en clair : la liste de choix se
                    // consulte EN PLEIN TOUR, c'est-à-dire au moment où on a le
                    // plus besoin de savoir. Traduit côté serveur, comme partout.
                    'avantages' => MotsClesEquipement::avantages((array) $objet->effet),
                    // ⚠ `cibles` PAR ENTRÉE, comme pour les sorts : la Poudre
                    // vise un héros, le Sceptre un monstre, la Cape personne.
                    // Une liste au niveau de l'option serait fausse pour deux
                    // des trois.
                    ...$this->ciblesObjet(
                        $quete, $personnage, (string) ($objet->effet['cible'] ?? 'soi'),
                        tombeAdmis: ! empty($objet->effet['releve']),
                        objet: $objet,
                    ),
                ];

                continue;
            }

            // POTIONS — `MoteurPotions` n'accepte que la catégorie
            // `consommable` (et jamais un `activable`, déjà traité et sorti
            // par le `continue` ci-dessus), c'est le même filtre que
            // `/moi.consommables`.
            //
            // ⚠ CIBLE ADJACENTE (René, 2026-09-11) : `effet.cible` peut
            // désormais valoir `heros_adjacent` — tendre sa potion à un
            // voisin, pas seulement la boire soi-même. `ciblesObjet()` filtre
            // alors chaque candidat par `estAccessible()` : la restriction de
            // classe d'une carte suit qui VA BOIRE, jamais qui la sort du
            // sac (`MoteurPotions::boire()` la revérifie côté résolveur). Pour
            // `soi` — l'écrasante majorité des potions — `ciblesObjet()` ne
            // construit toujours rien, et c'est l'accessibilité du PORTEUR
            // qui décide, comme avant : comportement inchangé.
            // ENTRE DEUX QUÊTES (Potion of Charm, `MotsClesEquipement::CLES_AU_HUB`) :
            // jamais offerte en quête — le résolveur la refuse
            // (`MoteurPotions::boire()`), donc le menu ne la propose pas.
            if ($objet->categorie === 'consommable' && empty($objet->effet['activable'])
                && ! MotsClesEquipement::estAuHub((array) $objet->effet)) {
                $ciblePotion = (string) ($objet->effet['cible'] ?? MotsClesSort::CIBLE_SOI);
                $ciblesPotion = $this->ciblesObjet($quete, $personnage, $ciblePotion, objet: $objet);

                // « Le menu n'offre jamais ce que le résolveur va refuser » :
                // sur `soi`, seule l'accessibilité du porteur compte ; sur
                // `heros_adjacent`, l'entrée n'apparaît QUE s'il reste au
                // moins un destinataire légal (soi compris) — jamais un
                // bouton qui répondrait toujours non.
                $offrable = $ciblePotion === MotsClesSort::CIBLE_SOI
                    ? $equipement->estAccessible($personnage, $objet)
                        && ! app(MoteurPotions::class)->sansEffet($personnage, (array) $objet->effet)
                    : $ciblesPotion !== [];

                // Potion à clause d'usage (Elder Wisdom : une par héros et par
                // quête, et seulement s'il y a quelque chose à récupérer) : même
                // prédicat que `MoteurPotions::boire()`.
                $offrable = $offrable && app(MoteurPotions::class)->offrable($personnage, $objet, $etat);

                if ($offrable) {
                    $entrees[] = [
                        'cle' => "objet:{$ligne->id}",
                        'inventaire_id' => $ligne->id,
                        'nom' => $objet->nom,
                        // La Potion d'héroïsme se boit AVANT la frappe qu'elle double, et son effet
                        // ne vaut que ce tour (2026-10-17) : le libellé le dit, au lieu de « Boire ».
                        'detail' => MoteurPotions::sePoseAvantAttaque((array) $objet->effet)
                            ? "Boire avant d'attaquer : une seconde frappe, ce tour seulement"
                            : 'Boire',
                        'cout' => 'gratuit',
                        'quantite' => (int) $ligne->quantite,
                        'avantages' => MotsClesEquipement::avantages((array) $objet->effet),
                        ...$ciblesPotion,
                    ];
                }
            }
        }

        // SALLE SANS MAGIE (mode classique, lot E2 — G0052 q. 10 G) : « No spells, artifacts, or equipment may be used in the
        // arena. […] Potions and elixirs can be used. » — la liste blanche ne garde que ce qui se BOIT (consommable non activable).
        if (\App\Partie\Classique\SalleSansMagie::pourHeros($personnage)) {
            $entrees = array_values(array_filter($entrees, function (array $entree) use ($personnage) {
                $objet = isset($entree['inventaire_id']) ? $personnage->inventaire()->with('objet')->find($entree['inventaire_id'])?->objet : null;

                return $objet !== null && $objet->categorie === 'consommable' && empty($objet->effet['activable']);
            }));
        }

        // Une fois l'action jouée (`$aAgi`, seconde frappe comprise), la liste ne garde que le GRATUIT :
        // une entrée au coût `action` (eau bénite, cor, artefact activable à 'action') ne se joue plus.
        // Ce filtre est la liste que l'option porte, donc aussi la liste blanche que `entreeChoisie()`
        // relit : une entrée retirée ici est refusée là-bas, sans second prédicat.
        if ($aAgi) {
            $entrees = array_values(array_filter($entrees, static fn (array $entree) => ($entree['cout'] ?? null) !== 'action'));
        }

        if ($entrees === []) {
            return [];
        }

        return [[
            'id' => 'utiliser_objet',
            'libelle' => 'Utiliser un objet',
            'type' => 'objet_libre',
            'parametres' => ['objets' => $entrees],
        ]];
    }

    /**
     * La Mare que ce héros peut boire AU LIEU de fouiller (`soin_a_la_fouille`,
     * lue en UN point : `MoteurTerrain`), ou `null`. Une salle avec une mare, un
     * héros blessé : ni plus, ni moins — « restore 1 lost Body Point ».
     *
     * ⚠ L'appelant a déjà établi que la fouille de trésor de cette salle est
     * offerte (`salleFouillableTresor()`) : cette méthode ne rejuge pas ce qui
     * est la même précondition.
     *
     * @return array{x: int, y: int, nom: string, soin: int}|null
     */
    private function mareOfferte(Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat): ?array
    {
        if ($etat === null || $etat->position_x === null || $quete->carte === null
            || (int) $personnage->pv_body >= (int) $personnage->pv_body_max) {
            return null;
        }

        $salle = Salles::indexDe(
            (array) data_get($quete->carte->grille, 'salles', []),
            (int) $etat->position_x, (int) $etat->position_y,
        );

        return $salle === null ? null : app(MoteurTerrain::class)->mareDeLaSalle($quete->carte, $salle);
    }

    /**
     * La cheminée de la salle du héros lui offre-t-elle le soin à la place de la
     * fouille ? Même lecture de salle que `mareOfferte()` ; la règle elle-même est
     * dans `MoteurCheminee`, jamais recopiée ici.
     */
    private function cheminéeOfferte(Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat): bool
    {
        if ($etat === null || $etat->position_x === null || $quete->carte === null) {
            return false;
        }

        $salle = Salles::indexDe(
            (array) data_get($quete->carte->grille, 'salles', []),
            (int) $etat->position_x, (int) $etat->position_y,
        );

        return $salle !== null && app(MoteurCheminee::class)->soinOffert($quete, $personnage, $salle);
    }

    private function salleFouillableTresor(Quete $quete, ?EtatPersonnageQuete $etat): bool
    {
        if ($etat === null || $etat->position_x === null || $quete->carte === null) {
            return false;
        }

        $salles = (array) data_get($quete->carte->grille, 'salles', []);
        $salle = null;
        $index = null;

        $index = Salles::indexDe($salles, (int) $etat->position_x, (int) $etat->position_y);
        $salle = $index === null ? null : $salles[$index];

        if ($salle === null) {
            return false; // couloir : pas de fouille de trésor
        }

        // Lot K5e : salle qu'on ne fouille pas (`regles.sans_fouille`).
        if ($quete->fouilleInterditeEn((int) $etat->position_x, (int) $etat->position_y)) {
            return false;
        }

        // PLANQUE (mode classique, lot E2) : « may be searched for treasure once per quest » — tous héros confondus.
        if (app(\App\Partie\Classique\Planque::class)->fouilleFermee($quete, (int) $index)) {
            return false;
        }

        // Comme au plateau : CHAQUE héros fouille une fois par salle, et tire
        // sa propre carte. La fouille était close pour tout le groupe dès le
        // premier — les autres n'avaient jamais leur chance.
        if ($etat->personnage_id !== null && $quete->aFouille($index, (int) $etat->personnage_id)) {
            return false;
        }

        // Salle « vide » : aucun monstre actif révélé dans ses limites. Un monstre qui DORT n'y compte pas : fouiller
        // la salle est précisément ce qui réveille la gargouille-statue (Kellar's Keep q. 1 n.C), et une salle de
        // squelettes endormis garde son trésor (q. 5 n.A : « the first hero to search for treasure in this room finds
        // 500 gold pieces »). `MoteurDormants::estDormant()` — le même lecteur que la phase des monstres.
        $occupee = $quete->instancesMonstres()
            ->where('etat', 'actif')
            ->where('revele', true)
            ->with('monstre')
            ->get()
            // La salle EN L d'un plateau construit (`Salles::contientCase()`) : jamais son seul rectangle principal.
            ->filter(fn (InstanceMonstre $m) => $m->position_x !== null && Salles::contientCase($salle, (int) $m->position_x, (int) $m->position_y))
            ->reject(fn (InstanceMonstre $m) => app(MoteurDormants::class)->estDormant($m))
            ->isNotEmpty();

        return ! $occupee;
    }

    /**
     * Points de déplacement encore disponibles ce tour (E1) — LECTURE SEULE :
     * le restant mémorisé si le mouvement est entamé, sinon le total du tour
     * (Vent Véloce inclus, mais JAMAIS consommé ici : c'est le résolveur qui
     * consomme le buff au premier pas).
     */
    private function pointsRestants(Personnage $personnage, ?EtatPersonnageQuete $etat): int
    {
        if ($etat?->deplacement_restant !== null) {
            return (int) $etat->deplacement_restant;
        }

        return $this->deplacementDuTour($personnage, $etat)['total']
            * $this->sorts->multiplicateurDeplacement($personnage);
    }

    private function deplacementDuTour(Personnage $personnage, ?EtatPersonnageQuete $etat): array
    {
        $base = (int) $personnage->deplacement_base;

        if ($etat === null) {
            return [
                'base' => $base, 'de' => null, 'des' => [], 'de_annule' => false, 'de_annule_par' => null,
                'total' => $base, 'sans_menace' => false,
            ];
        }

        // ⚠ AU TOUR DU HÉROS, et plus au début du round (2026-09-16). Les menus
        // sont recalculés pour TOUS les héros après chaque choix : sans cette
        // garde, les quatre dés partaient ensemble dès le premier menu du
        // round, et la scène « au début d'un tour de joueur » que René demandait
        // n'avait aucun instant à qui appartenir. La colonne `deplacement_tour`
        // reste la garde d'unicité : un menu recalculé pendant le tour ne
        // relance rien et n'annonce rien deux fois.
        $groupe = $etat->quete?->groupe;
        // LE SOCLE (décision Q1 du mode classique, 2026-11-17) : RPG, base de classe + 1 d6 ; CLASSIQUE, deux dés rouges sans
        // base. `Groupe::socleDeDeplacement()`, le point de passage des trois calculs du jet.
        $socle = $groupe?->socleDeDeplacement($personnage) ?? ['base' => $base, 'des' => 1];
        $base = $socle['base'];

        if ($etat->deplacement_tour === null && ! $etat->tombe && ! $etat->a_joue
            && $groupe !== null && $this->ordreDuTour->estSonTour($groupe, (int) $personnage->id)) {
            // Armure lourde : « 1 red die only for movement » (carte Plate
            // Mail officielle 2021). `Deplacement` savait annuler le d6 depuis
            // toujours, mais aucun appelant ne le lui avait jamais dit — il
            // n'avait donc jamais joué, et l'armure la plus chère n'avait que
            // des avantages.
            // BOTTES ELFIQUES : « an extra red die for movement ». Le dé
            // supplémentaire est lancé ICI, avec les autres, parce que c'est
            // ICI que le jet du tour est fixé et mémorisé — le joueur le voit
            // avant de choisir sa case, et le résolveur ne relance jamais.
            $bottes = $this->charges->pieceActive(
                $personnage, MotsClesEquipement::DE_DEPLACEMENT_SUPPLEMENTAIRE, $etat,
            );

            // RAQUETTES DE VITESSE : même point de passage que
            // `ResolveurTour::resoudreDeplacement()` — le menu ne doit jamais
            // annoncer une portée que le résolveur refuserait ensuite. Ajouté
            // au socle passé à `calculer()`, JAMAIS à `$base` lui-même : la
            // valeur publiée de `base` reste celle du personnage seul (contrat
            // §« L'Armure de plates FAIT PERDRE LE DÉ », 2026-09-24).
            $bonusRaquettes = $etat->quete !== null
                ? $this->equipement->bonusDeplacementActif($personnage, $etat->quete)
                : 0;

            // ⚠ MÊME appel que celui qui nomme la source : `deDeplacementAnnule()`
            // et `sourceDeDeplacementAnnule()` sortent tous deux de
            // `Equipement::detailDeDeplacementAnnule()`, jamais d'une seconde
            // recherche qui pourrait nommer une armure dont l'effet vient
            // d'être annulé (Chevalier, Allégée).
            $deAnnuleEquipement = $this->equipement->deDeplacementAnnule($personnage);
            $sourceEquipement = $this->equipement->sourceDeDeplacementAnnule($personnage);

            // ÉTAT DE CHOC (*Against the Ogre Horde* p. 9, René 2026-10-01) :
            // « can only roll one red movement die. » Chez nous (base de
            // classe + UN SEUL d6, écart assumé du projet), « un seul dé » se
            // lit EXACTEMENT comme la Plate Mail — le d6 ne compte plus, le
            // porteur avance de sa base : `deplacement_sans_d6`/`$deAnnule`
            // est la SEULE lecture de cette phrase dans le projet, jamais une
            // seconde interprétation.
            //
            // ⚠ UNION, pas une délégation à `detailDeDeplacementAnnule()` :
            // cette méthode exempte le CHEVALIER (« les armures ne nuisent pas
            // à son mouvement ») — une exemption de classe propre au MALUS
            // D'ARMURE. Le choc, lui, « applies to every creature » (confirmé
            // Hasbro) : un Chevalier en choc perd son dé comme n'importe qui.
            $enChoc = $personnage->estEnChoc();
            // LA CHARGE (mode classique, lot K5k) : « 1 dé au lieu de 2 » (René, 2026-11-17) — la même mécanique que
            // la plate ; les deux ensemble ne barrent qu'un dé (une union, comme le choc).
            $chargeEtat = $etat->quete !== null ? app(\App\Partie\Classique\Charge::class)->etat($etat->quete) : null;
            $porteCharge = $chargeEtat !== null && (int) ($chargeEtat['porteur_id'] ?? 0) === (int) $personnage->id;
            $deAnnule = $deAnnuleEquipement || $enChoc || $porteCharge;
            $deAnnulePar = match (true) {
                $enChoc && $deAnnuleEquipement => "{$sourceEquipement} + État de choc",
                $enChoc => 'État de choc',
                $porteCharge && ! $deAnnuleEquipement => 'Charge : '.$chargeEtat['nom'],
                default => $sourceEquipement,
            };

            // UNTHREATENED MOVEMENT (FL-Q p. 7, First Light, 2026-09-30) :
            // sans monstre actif révélé n'importe où sur le plateau de la
            // quête, chaque dé de mouvement compte 4 au lieu d'être lancé.
            // `Quete::monstreActifRevele()` est le SEUL calcul de la menace
            // (même filtre que `EtatGroupe::sceneAmbiance()`) — ce point de
            // passage unique («le dé de ce tour ») est celui que lit aussi le
            // repli de `ResolveurTour::resoudreDeplacement()`.
            $sansMenace = $etat->quete !== null && ! $etat->quete->monstreActifRevele();

            // DRAKEHIDE CUIRASS (Wizards of Morcar, doc 18) : « fixes your
            // movement at 8 spaces instead of rolling the dice » — REMPLACE
            // tout le calcul qui précède (base, Raquettes, Bottes, menace),
            // la carte ne compose avec aucune d'elles. Vérifié EN PREMIER :
            // c'est le seul endroit qui calcule ET persiste le jet du tour.
            // POTION DE VITESSE ELFIQUE (F7539 p. 2) : « move up to 12 squares per turn instead of rolling the red dice » —
            // le même remplacement, tiré d'un BUFF tant qu'il tient ; le plus grand l'emporte.
            $deplacementFixe = max(
                $this->equipement->deplacementFixe($personnage),
                $this->sorts->valeurBuff($personnage, MotsClesEquipement::DEPLACEMENT_FIXE),
            );

            $jet = $deplacementFixe > 0
                ? new ResultatDeplacement(base: $deplacementFixe, de: null, total: $deplacementFixe)
                : (new Deplacement($this->des))->calculer(
                    $base + $bonusRaquettes,
                    $deAnnule,
                    (int) (($bottes?->objet?->effet ?? [])[MotsClesEquipement::DE_DEPLACEMENT_SUPPLEMENTAIRE] ?? 0),
                    $sansMenace,
                    $socle['des'],
                );

            // Détail RÉEL du jet, persisté au lancer — une colonne, jamais un
            // cache (règle consolidée du projet) — pour que la face survive à
            // un menu régénéré plus tard dans le même tour. `deplacement_tour`
            // ne garde que le total ; c'était lui seul, et `de` se voyait
            // reconstitué comme `total − base`, faux dès qu'un malus mordait,
            // puis carrément absent quand le dé ne compte plus du tout
            // (contrat §« L'Armure de plates FAIT PERDRE LE DÉ », 2026-09-24).
            $etat->update([
                'deplacement_tour' => $jet->total,
                'detail_deplacement_tour' => [
                    'base' => $base,
                    'des' => $jet->des,
                    'de_annule' => $jet->deAnnule,
                    'de_annule_par' => $jet->deAnnule ? $deAnnulePar : null,
                    ...($jet->desAnnules !== [] ? ['des_annules' => $jet->desAnnules] : []), // classique seulement
                    'sans_menace' => $jet->sansMenace,
                ],
            ]);

            $this->annoncerDeplacement($groupe, $personnage, $etat, $jet, $base, $bonusRaquettes, $deAnnulePar);

            // VISION DU FUTUR (2026-10-08) : « You may re-roll all dice for any one …
            // movement roll » — proposée JUSTE APRÈS le jet. Tant que l'offre attend,
            // le héros ne joue pas (`ResolveurTour::resoudre()` refuse) et les EFFETS
            // du jet (usure des bottes, Évanescence) ne s'appliquent pas encore : ils
            // sont rendus à l'issue RETENUE, par `effetsDuJet()`, à la réponse.
            $enAttente = app(MoteurReactions::class)->proposerRelanceDeplacement(
                $groupe, $personnage, $etat, $jet, [
                    'base' => $base,
                    'base_calcul' => $base + $bonusRaquettes,
                    'bonus_equipement' => $bonusRaquettes,
                    'de_annule' => $deAnnule,
                    'de_annule_par' => $deAnnulePar,
                    'des_supplementaires' => (int) (($bottes?->objet?->effet ?? [])[MotsClesEquipement::DE_DEPLACEMENT_SUPPLEMENTAIRE] ?? 0),
                    'sans_menace' => $sansMenace,
                    'des_de_base' => $socle['des'],
                ],
            );

            if (! $enAttente) {
                $this->effetsDuJet($personnage, $etat, $jet);
            }
        }

        $total = $etat->deplacement_tour ?? $base;
        $detail = $etat->detail_deplacement_tour;

        if ($detail === null) {
            // Compat : une ligne déjà en tour au moment où cette colonne est
            // apparue (ou un très ancien snapshot restauré) porte un total
            // mais pas de détail. On retombe sur l'ancienne reconstitution —
            // fausse dès qu'un malus mordait, muette sur un dé annulé —
            // plutôt que de perdre le tour en cours ; transitoire, un seul
            // tour au pire.
            $detail = [
                'base' => $base,
                'des' => array_values(array_filter([$total > $base ? $total - $base : null])),
                'de_annule' => false,
                'de_annule_par' => null,
                // Jamais rétroactif : une ligne antérieure à cette colonne ne
                // peut pas dire si la table était menacée au moment du jet.
                'sans_menace' => false,
            ];
        }

        return [
            'base' => (int) $detail['base'],
            'de' => $detail['des'][0] ?? null,
            'des' => array_values((array) $detail['des']),
            'de_annule' => (bool) $detail['de_annule'],
            'de_annule_par' => $detail['de_annule_par'] ?? null,
            // Lesquels sont barrés (2026-11-17, mode classique : un des deux dés) — la manette barre ceux-là seulement.
            // Absente en mode RPG : son payload ne change pas (René, 2026-11-17).
            ...(($detail['des_annules'] ?? []) !== [] ? ['des_annules' => array_values((array) $detail['des_annules'])] : []),
            'total' => $total,
            'sans_menace' => (bool) ($detail['sans_menace'] ?? false),
        ];
    }

    /**
     * La portée ANNONCÉE d'un tour entamé à neuf : le total du jet, multiplié
     * (Vent Véloce, potion de vitesse), puis les cases EN PLUS de la potion de
     * dextérité — ajoutées après, « une potion de vitesse ne double pas le
     * bonus de l'autre ».
     *
     * ⚠ Miroir de `ResolveurTour::pointsDeplacement()`, et désormais lu aux
     * DEUX endroits qui l'annoncent : l'option `se_deplacer` et la scène de
     * début de tour. Écrite deux fois, la table aurait pu promettre 9 cases
     * quand le téléphone en offrait 14.
     *
     * @return array{multiplicateur: int, bonus: int, portee: int}
     */
    private function porteeDuTour(Personnage $personnage, int $totalTour): array
    {
        $multiplicateur = $this->sorts->multiplicateurDeplacement($personnage);
        $bonus = $this->sorts->bonusDes($personnage, 'bonus_deplacement');

        return [
            'multiplicateur' => $multiplicateur,
            'bonus' => $bonus,
            'portee' => $totalTour * $multiplicateur + $bonus,
        ];
    }

    /**
     * La SCÈNE de début de tour, sur l'écran de table (`genre: deplacement`).
     *
     * Émise ICI parce que c'est le seul instant où les dés RÉELS existent —
     * `$jet` vient tout juste d'être lancé, avant même sa persistance. Le
     * détail est désormais aussi en colonne (`detail_deplacement_tour`), mais
     * la scène reste construite depuis l'objet frais plutôt que de relire ce
     * qui vient d'être écrit.
     *
     * `deAnnulePar` (2026-09-24, contrat §« L'Armure de plates FAIT PERDRE LE
     * DÉ ») est le nom de la pièce qui annule le d6 — sorti du MÊME appel que
     * `$jet->deAnnule` chez l'appelant (`Equipement::detailDeDeplacementAnnule()`),
     * jamais recalculé ici.
     *
     * ⚠ Best-effort : une diffusion qui échoue ne doit jamais faire échouer la
     * composition du menu — le joueur resterait sans rien à jouer.
     */
    private function annoncerDeplacement(
        Groupe $groupe,
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        ResultatDeplacement $jet,
        int $base,
        int $bonusEquipement,
        ?string $deAnnulePar,
    ): void {
        try {
            $portee = $this->porteeDuTour($personnage, $jet->total);

            broadcast(new SceneTable(
                $groupe,
                $this->scenes->deplacement($personnage->fresh() ?? $personnage, [
                    'base' => $base,
                    'des' => $jet->des !== [] ? $jet->des : array_filter([$jet->de]),
                    'bonus_equipement' => $bonusEquipement,
                    'de_annule' => $jet->deAnnule,
                    'de_annule_par' => $jet->deAnnule ? $deAnnulePar : null,
                    ...($jet->desAnnules !== [] ? ['des_annules' => $jet->desAnnules] : []), // classique seulement
                    // UNTHREATENED MOVEMENT (FL-Q p. 7) : DÉCISION publiée par
                    // le serveur, jamais recalculée par la table.
                    'sans_menace' => $jet->sansMenace,
                    'total_jet' => $jet->total,
                    'multiplicateur' => $portee['multiplicateur'],
                    'bonus_potion' => $portee['bonus'],
                    'portee' => $portee['portee'],
                ]),
                (int) Evenement::query()->where('groupe_id', $groupe->id)->max('sequence'),
            ));
        } catch (\Throwable $e) {
            Log::warning('Scène de début de tour impossible.', [
                'personnage_id' => $personnage->id,
                'erreur' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Les EFFETS d'un jet de déplacement, une fois son résultat RETENU : l'usure
     * des *Bottes elfiques* (dés identiques) et la rupture d'*Évanescence*. Un seul
     * point de passage — le jet du tour les appelle tout de suite, ou la réponse à
     * une *Vision du futur* les appelle à l'issue qu'elle a décidée.
     */
    public function effetsDuJet(Personnage $personnage, EtatPersonnageQuete $etat, ResultatDeplacement $jet): void
    {
        $bottes = $this->charges->pieceActive(
            $personnage, MotsClesEquipement::DE_DEPLACEMENT_SUPPLEMENTAIRE, $etat,
        );

        $this->userSurDesIdentiques($personnage, $etat, $bottes, $jet);

        // ÉVANESCENCE : « The hero moves unseen if they roll an 8 or lower
        // on their red movement dice. If a 9, 10, 11, or 12 is rolled, the
        // spell ends. » Le plateau lance 2 dés rouges ; nous lançons UN d6
        // et rompons à 5+ (décision de René, 2026-08-12) — une chance sur
        // trois, contre un peu plus d'une sur quatre au plateau.
        //
        // ⚠ C'est bien le JET DU TOUR qui décide, pas le déplacement
        // effectif : le sort tient ou tombe avant que le héros n'ait fait
        // un pas.
        // MODE CLASSIQUE (2026-11-17) : deux dés rouges comme au plateau, donc la règle du livret telle quelle — « 8 or
        // lower » le sort tient, 9 à 12 il tombe. La somme des dés LANCÉS (un dé barré par l'armure a été lancé).
        $classique = (bool) $etat->quete?->groupe?->estClassique();
        $valeur = $classique ? array_sum($jet->des) : $jet->de;
        if ($valeur >= ($classique ? self::RUPTURE_EVANESCENCE_CLASSIQUE : self::RUPTURE_EVANESCENCE)) {
            $this->sorts->rompreEvanescence($personnage, $valeur);
        }
    }

    /**
     * RELANCE du d6 du tour (*Vision du futur*) : même calcul que l'ouverture du
     * tour — `$params` est exactement ce que `deplacementDuTour()` a passé à
     * `Deplacement::calculer()` —, nouveau jet persisté, annoncé à la table, ses
     * effets appliqués.
     *
     * @param  array<string, mixed>  $params
     */
    public function relancerDeplacementDuTour(Groupe $groupe, Personnage $personnage, EtatPersonnageQuete $etat, array $params): ResultatDeplacement
    {
        $jet = (new Deplacement($this->des))->calculer(
            (int) $params['base_calcul'],
            (bool) $params['de_annule'],
            (int) $params['des_supplementaires'],
            (bool) $params['sans_menace'],
            (int) ($params['des_de_base'] ?? 1),
        );

        $etat->update([
            'deplacement_tour' => $jet->total,
            'detail_deplacement_tour' => [
                'base' => (int) $params['base'],
                'des' => $jet->des,
                'de_annule' => $jet->deAnnule,
                'de_annule_par' => $jet->deAnnule ? ($params['de_annule_par'] ?? null) : null,
                ...($jet->desAnnules !== [] ? ['des_annules' => $jet->desAnnules] : []), // classique seulement
                'sans_menace' => $jet->sansMenace,
            ],
        ]);

        $this->annoncerDeplacement(
            $groupe, $personnage, $etat, $jet, (int) $params['base'],
            (int) $params['bonus_equipement'], $params['de_annule_par'] ?? null,
        );

        $this->effetsDuJet($personnage, $etat, $jet);

        return $jet;
    }

    /**
     * *Bottes elfiques* : « The boots wear out if the Elf rolls identical
     * numbers on any 3 dice. »
     *
     * ⚠ DEUX dés chez nous, pas trois (arbitrage de René, 2026-09-03) : notre
     * jet est socle + 1d6 et les bottes le portent à 2d6 ; exiger un triple sur
     * deux dés aurait donné des bottes éternelles. L'usure tombe donc une fois
     * sur six au lieu d'une sur trente-six — la règle est la même, sa cadence
     * suit le nombre de dés que nous lançons.
     *
     * ⚠ Elle est JOURNALISÉE : une pièce qui disparaît du sac sans un mot est
     * exactement l'effet automatique inannoncé que le projet refuse ailleurs.
     */
    private function userSurDesIdentiques(
        Personnage $personnage,
        EtatPersonnageQuete $etat,
        ?Inventaire $ligne,
        ResultatDeplacement $jet,
    ): void {
        $effet = (array) ($ligne?->objet?->effet ?? []);

        // UNTHREATENED MOVEMENT (FL-Q p. 7) : sans menace, les deux dés valent
        // 4 par construction — « identiques » à chaque tour, pas une fois sur
        // six. L'usure lit un COUP DE CHANCE sur un jet réel ; un dé qui n'a
        // jamais été lancé ne peut pas en être un.
        if ($ligne === null
            || empty($effet[MotsClesEquipement::USURE_SUR_DES_IDENTIQUES])
            || $jet->sansMenace
            || count($jet->des) < 2
            || count(array_unique($jet->des)) !== 1) {
            return;
        }

        $groupe = $etat->quete?->groupe;
        $nom = $ligne->objet?->nom;

        $ligne->delete();

        if ($groupe !== null) {
            Journal::ajouter($groupe, 'systeme', [
                'type' => 'objet_use',
                'objet' => $nom,
                'des' => $jet->des,
            ], ['nom' => $personnage->nom]);
        }
    }

    /**
     * Les cases où ce héros peut FINIR son déplacement, avec leur coût — la liste
     * que porte `se_deplacer.parametres.destinations` (2026-10-10), et dont la
     * VACUITÉ retire « Se déplacer » du menu (ce que faisait `peutSeDeplacer()`).
     * `null` = on ne peut pas trancher (pas de carte, pas de position, héros à
     * terre) : l'option reste offerte, sans liste — ne jamais masquer à tort.
     *
     * ⚠ UN SEUL point de passage : `DeplacementHeros`, qui est aussi le code de la
     * RÉSOLUTION. Ce corps reconstruisait jusqu'ici sa PROPRE grille (une copie de
     * `FabriqueGrille::pour()` + les levées de talents, dont `terrainEntravantIgnore`
     * qu'il oubliait) et la manette, elle, refaisait tout le parcours en JS :
     * deux copies de la règle, chacune ayant déjà fait mentir le menu en partie
     * réelle — héros encerclé d'ALLIÉS privé de « Se déplacer » (2026-09-11),
     * Rogue encerclé de monstres, bloc tombé enjambé à l'écran (verdict Jungle,
     * 2026-10-10 : 6 points annoncés, 8 payés).
     *
     * @return list<array{x: int, y: int, cout: int}>|null
     */
    private function destinationsDuTour(Quete $quete, Personnage $personnage, ?EtatPersonnageQuete $etat, int $portee): ?array
    {
        if ($etat === null || $etat->position_x === null || $etat->tombe || $quete->carte === null) {
            return null;
        }

        return $this->deplacement->destinations($quete, $personnage, $etat, $portee);
    }

    /**
     * L'option « s'écarter du bloc » (Chute de blocs, livret p. 14 : « the hero then decides to move ahead or move back
     * to an empty square »), ou `null` s'il n'y a nulle part où aller. La liste blanche est celle posée au déclenchement ;
     * pour un héros relevé un tour plus tard (`apres_chute`), elle est relue sur la carte d'AUJOURD'HUI — une case prise
     * entre-temps tombe, et s'il n'en reste aucune, toute case libre au contact du bloc la remplace.
     *
     * @param  array<string, mixed>  $attente  `etat_personnage_quete.piege_a_ecarter`
     * @return array<string, mixed>|null
     */
    private function optionEcartDuBloc(Quete $quete, Personnage $personnage, array $attente): ?array
    {
        $bloc = ['x' => (int) ($attente['x'] ?? 0), 'y' => (int) ($attente['y'] ?? 0)];
        $cases = array_values((array) ($attente['cases'] ?? []));
        $apresChute = ! empty($attente['apres_chute']);

        if ($apresChute) {
            $grille = FabriqueGrille::pour($quete, exceptPersonnageId: $personnage->id);
            $libres = array_values(array_filter($cases, fn (array $c) => $grille->estTraversable((int) $c['x'], (int) $c['y'])));

            if ($libres === []) {
                foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                    if ($grille->estTraversable($bloc['x'] + $dx, $bloc['y'] + $dy)) {
                        $libres[] = ['x' => $bloc['x'] + $dx, 'y' => $bloc['y'] + $dy, 'sens' => 'cote'];
                    }
                }
            }

            $cases = $libres;
        }

        if ($cases === []) {
            return null;
        }

        return [
            'id' => 's_ecarter_du_bloc',
            'libelle' => 'S\'écarter du bloc de pierre',
            'type' => 's_ecarter_du_bloc',
            'parametres' => [
                'bloc' => $bloc,
                // Liste blanche — le résolveur la relit sur CETTE option, jamais reconstruite depuis la colonne.
                'cases' => $cases,
                ...($apresChute ? ['apres_chute' => true] : []),
            ],
        ];
    }

    /**
     * Publie `creneau` sur chaque option du menu (contrat « creneau — chaque
     * option dit ce qu'elle coûte », 2026-09-18) : la valeur que rend
     * `ResolveurTour::creneauOption()` pour son `type`, TELLE QUELLE.
     *
     * ⚠ UN SEUL POINT DE PASSAGE : cette méthode n'introduit AUCUNE table de
     * correspondance à elle — elle appelle celle de `ResolveurTour`. Recopier
     * le `match` ici referait exactement l'erreur qu'on corrige côté client
     * (`ActionTab.creneauConsomme()`, qui a menti trois fois en gardant sa
     * propre copie de cette règle). Les quatre points de sortie de `generer()`
     * passent tous par ici avant de rendre leurs options.
     *
     * Et `perd_deplacement` (2026-10-09) sur chaque option d'ACTION, avec la même
     * valeur pour tout le menu : le reliquat que l'action confisquerait, décidé
     * par `ResolveurTour::casesPerduesParAction()` (`$perteDeplacement`, calculé
     * une fois par `genererBrut()`). Toujours présent sur une action, `0` compris,
     * pour que la manette n'ait qu'un champ à lire.
     *
     * Et `perd_attaque_supplementaire` (décision de René, 2026-10-22) sur chaque option de
     * MOUVEMENT : vrai quand la seconde frappe est en attente (`ResolveurTour::secondeFrappeEnAttente()`,
     * calculé une fois par `genererBrut()`), c'est-à-dire quand bouger la fait perdre. Toujours présent
     * sur un mouvement, `false` compris.
     *
     * @param  list<array<string, mixed>>  $options
     * @return list<array<string, mixed>>
     */
    private function avecCreneaux(array $options, int $perteDeplacement = 0, bool $secondeFrappeEnAttente = false): array
    {
        return array_map(
            static function (array $option) use ($perteDeplacement, $secondeFrappeEnAttente) {
                $creneau = ResolveurTour::creneauDeLOption($option);

                return $option + ['creneau' => $creneau]
                    + ($creneau === 'action' ? ['perd_deplacement' => $perteDeplacement] : [])
                    + ($creneau === 'mouvement' ? ['perd_attaque_supplementaire' => $secondeFrappeEnAttente] : []);
            },
            $options,
        );
    }

    /**
     * Menu d'un héros — POINT UNIQUE du filtre d'attaque (Wizards of Morcar,
     * 2026-10-06). Un héros INVISIBLE (condition « Caché », *Invisibility* :
     * « While invisible, you may not attack ») ne voit AUCUNE de ses options
     * d'attaque : arme, lancer, Furie, frappe balayée, technique du Moine,
     * rayon, brasier, meuble attaquable. Le garde-fou de CORRECTION est
     * `ResolveurTour::resoudre()`, qui lit le MÊME prédicat
     * ({@see self::estAttaqueDuHeros()}), puis `ResolveurTour::frapper()` pour
     * toute frappe — « le menu ne propose jamais ce que le résolveur refusera ».
     *
     * Le filtre porte sur le menu ENTIER, après tous les chemins de
     * `genererBrut()` (il y a des `return` anticipés : attaque supplémentaire,
     * rejetons…), et nulle part ailleurs. Le menu de l'ALLIÉ
     * ({@see genererMenuAllie()}) n'est pas concerné : « you may not attack »
     * lie le héros, pas la figure qu'il contrôle.
     *
     * @return array{situation: string, options: list<array<string, mixed>>}
     */
    public function generer(Groupe $groupe, Personnage $personnage): array
    {
        // ENDORMI (Sommeil de Dread, sort héros en tir ami) : son tour est SAUTÉ, et rien d'autre ne se joue. Le menu ne lui
        // offre que cela — une seule option claire ; le résolveur (`ResolveurTour::resoudre()`) refuse le reste (lot E4, remarque 5).
        if (app(\App\Partie\MoteurDread::class)->herosSousCondition($personnage, 'Endormi')) {
            return [
                'situation' => "{$personnage->nom} dort : son tour est sauté, à moins qu'une attaque ne le réveille.",
                'options' => [['id' => 'attendre', 'libelle' => 'Dormir — passer le tour', 'type' => 'attente']],
            ];
        }

        $menu = $this->genererBrut($groupe, $personnage);
        $menu = $this->menuDeManoeuvre($groupe, $personnage, $menu);

        if (! $this->sorts->attaqueInterdite($personnage)) {
            return $menu;
        }

        $menu['options'] = array_values(array_filter(
            $menu['options'],
            static fn (array $option) => ! self::estAttaqueDuHeros($option),
        ));

        return $menu;
    }

    /**
     * ARÈNE, lot T5 — la MANŒUVRE DE BASE du combattant seul (F9528 p. 16, `App\Partie\Arene\ManoeuvreSolo`) : « either
     * moving up to their movement speed or rolling 2 Attack dice against an adjacent creature ». Le menu ordinaire du
     * héros est RESTREINT à ce que la manœuvre permet — sa propre activation, jouée ou non, n'y entre pas — la liste que le résolveur
     * revalide (`ManoeuvreSolo::TYPES_PERMIS`) — et reçoit la frappe à 2 dés tant qu'aucun pas n'est fait. Les cibles
     * sont celles de l'arme en main AU CONTACT : la diagonale d'une arme longue y est donc comprise (« if they can
     * usually attack diagonally »).
     *
     * @param  array{situation: string, options: list<array<string, mixed>>}  $menu
     * @return array{situation: string, options: list<array<string, mixed>>}
     */
    private function menuDeManoeuvre(Groupe $groupe, Personnage $personnage, array $menu): array
    {
        $quete = $groupe->queteCourante;
        $etat = $quete?->etatsPersonnages()->where('personnage_id', $personnage->id)->first();

        // ⚠ Pas de garde sur `a_joue` : la manœuvre se joue aussi après une activation déjà jouée (lettre du livret,
        // 2026-11-12) — `manoeuvre_arene` seul dit que la main est à la manœuvre.
        if ($etat === null || ! $etat->manoeuvre_arene || $etat->tombe) {
            return $menu;
        }

        $options = array_values(array_filter(
            $menu['options'],
            static fn (array $o) => in_array($o['type'] ?? null, \App\Partie\Arene\ManoeuvreSolo::TYPES_PERMIS, true),
        ));

        $options = array_map(static fn (array $o) => ($o['type'] ?? null) === 'attente'
            ? ['libelle' => $etat->deplacement_restant !== null ? 'Terminer la manœuvre' : 'Passer la manœuvre'] + $o
            : $o, $options);

        // POTIONS PENDANT LA MANŒUVRE (René, 2026-11-12) : `utiliser_objet` n'y garde que les objets GRATUITS — boire une
        // potion n'est pas un geste de manœuvre ; l'eau bénite, le cor ou un artefact « à l'action » en seraient un.
        // Cette liste est celle que `entreeChoisie()` revalide : un objet retiré ici est refusé là-bas.
        $options = array_values(array_filter(array_map(static function (array $o) {
            if (($o['type'] ?? null) !== 'objet_libre') {
                return $o;
            }
            $o['parametres']['objets'] = array_values(array_filter(
                $o['parametres']['objets'] ?? [],
                static fn (array $entree) => ($entree['cout'] ?? 'action') !== 'action',
            ));

            return $o['parametres']['objets'] === [] ? null : $o;
        }, $options)));

        if (! $etat->a_deplace && $etat->deplacement_restant === null) {
            $arme = $personnage->inventaire()->where('emplacement', 'arme_principale')->with('objet')->first()?->objet;
            $cibles = array_values(array_filter(
                $this->ciblesPourArme($quete, $etat, $personnage, $arme)['attaquer'],
                static fn (array $c) => empty($c['distance']),
            ));

            if ($cibles !== []) {
                $n = \App\Partie\Arene\ManoeuvreSolo::DES_ATTAQUE;
                $attaque = $this->avecCreneaux([[
                    'id' => 'manoeuvre_attaquer',
                    'libelle' => "Frapper à {$n} dés",
                    'type' => \App\Partie\Arene\ManoeuvreSolo::TYPE_ATTAQUE,
                    'lancer' => false,
                    'parametres' => ['arme' => 'arme_principale', 'cibles' => array_map(
                        static fn (array $c) => array_diff_key($c, array_flip(['mains_nues', 'des_attaque', 'indication'])) + ['des_attaque' => $n],
                        $cibles,
                    )],
                ]]);
                array_unshift($options, $attaque[0]);
            }
        }

        return [
            'situation' => 'Seul en lice : manœuvre de base — se déplacer jusqu\'à votre mouvement OU frapper à '
                .\App\Partie\Arene\ManoeuvreSolo::DES_ATTAQUE.' dés une créature au contact.',
            'options' => $options,
        ];
    }

    /** Types d'option qui LANCENT un sort (sort connu, parchemin, concentration). */
    public const TYPES_LANCER_DE_SORT = ['sort', 'parchemin', 'concentration'];

    /** Le prédicat UNIQUE « cette option lance un sort » : lu par le menu et par le résolveur (grésil aveuglant). */
    public static function estLancerDeSort(array $option): bool
    {
        return in_array($option['type'] ?? null, self::TYPES_LANCER_DE_SORT, true);
    }

    /** Types d'option qui frappent AVEC le héros lui-même (jamais le menu d'un allié). */
    // `tir_traversant` (Flèche traversante, lot A) est une attaque : un héros caché ne tire pas.
    // `manoeuvre_attaque` (arène, lot T5) : la frappe à 2 dés du combattant seul est une attaque comme une autre.
    public const TYPES_ATTAQUE_HEROS = ['attaque', 'attaque_balayee', 'rayon', 'degat_differe', 'attaquer_mobilier', 'frapper_danger', 'tir_traversant', 'manoeuvre_attaque'];

    /** Le prédicat UNIQUE « cette option est une attaque du héros » : lu par le menu et par le résolveur. */
    public static function estAttaqueDuHeros(array $option): bool
    {
        return in_array($option['type'] ?? null, self::TYPES_ATTAQUE_HEROS, true);
    }

    /**
     * Le suffixe de DIRECTION d'un geste sur une porte : « " au nord" », « " à l'ouest" » —
     * vide quand une seule porte est offerte ce tour, pour que son libellé ne bouge pas
     * (2026-10-17). Décidé ICI, par le serveur, relatif à la case du héros : deux
     * « Ouvrir la porte » identiques ne disent pas laquelle des deux portes elles ouvrent.
     * L'IA n'habille jamais un libellé mécanique (docs/contrat-api.md, puce « Libellé : la DIRECTION »).
     *
     * @param  array<string, mixed>  $porte
     */
    private function suffixeDirectionPorte(Quete $quete, array $porte, int $px, int $py, bool $plusieurs): string
    {
        if (! $plusieurs) {
            return '';
        }

        $direction = $this->portes->directionDepuis($quete->carte, $porte, $px, $py);

        return $direction === null ? '' : " {$direction}";
    }

    /** Ce que coûte le pas qui fait entrer un héros hors plateau sur la case de la porte : une case, comme au plateau. */
    public const COUT_ENTREE_DONJON = 1;

    /**
     * Le menu d'un héros qui attend HORS DU PLATEAU, devant la porte d'entrée. Deux gestes : entrer — se poser sur la
     * case de la porte, ce qui coûte {@see COUT_ENTREE_DONJON} case du déplacement du tour — ou attendre. Entrer n'est
     * offert que si la case est LIBRE et qu'il reste de quoi faire ce pas : le menu n'offre pas ce que le résolveur
     * (`ResolveurTour::resoudreEntreeDonjon()`) refuserait. Le déplacement du tour se lance ici, au tour du héros, par
     * le point de passage habituel (`deplacementDuTour()`).
     *
     * @return array{situation: string, options: list<array<string, mixed>>}
     */
    private function menuHorsPlateau(Groupe $groupe, Quete $quete, Personnage $personnage, EtatPersonnageQuete $etat): array
    {
        if ($etat->a_joue) {
            return ['situation' => 'Vous attendez devant la porte d\'entrée.', 'options' => []];
        }

        $options = [];
        $case = $quete->caseDEntree();
        $portee = $this->deplacementDuTour($personnage, $etat);
        $etat->refresh();
        $points = $etat->deplacement_restant !== null
            ? (int) $etat->deplacement_restant
            : $this->porteeDuTour($personnage, (int) $portee['total'])['portee'];

        $libre = $case !== null
            && ! FabriqueGrille::pour($quete, exceptPersonnageId: (int) $personnage->id)->estOccupeeParFigure($case['x'], $case['y']);

        if ($case !== null && $libre && ! $etat->a_deplace && $points >= self::COUT_ENTREE_DONJON
            && ! $this->sorts->deplacementInterdit($personnage)) {
            $options[] = [
                'id' => 'entrer_donjon',
                'libelle' => 'Entrer dans le donjon',
                'type' => 'entree_donjon',
                'parametres' => ['case' => $case, 'portee' => $points],
            ];
        }

        $options[] = ['id' => 'attendre', 'libelle' => 'Terminer le tour', 'type' => 'attente'];

        return [
            'situation' => $options[0]['id'] === 'entrer_donjon'
                ? 'Vous attendez devant la porte d\'entrée : entrer coûte une case de votre déplacement.'
                : 'Vous attendez devant la porte d\'entrée : quelqu\'un se tient sur le seuil.',
            'options' => $this->avecCreneaux($options),
        ];
    }

    /**
     * Le menu complet d'un héros, AVANT le filtre d'attaque — voir {@see generer()}.
     *
     * @return array{situation: string, options: list<array<string, mixed>>}
     */
    private function genererBrut(Groupe $groupe, Personnage $personnage): array
    {
        $quete = $groupe->phase === 'quete' ? $groupe->queteCourante : null;

        // Plus de repli « Le groupe se prépare au hub — attendre / continuer » (2026-10-17) :
        // il était servi ET accepté au hub. Un menu de quête n'existe pas hors quête, et
        // `GenererMenu` ne l'appelle jamais là ; l'appeler quand même est une faute.
        if ($quete === null) {
            throw new \LogicException('Aucun menu de quête hors quête : le hub n\'en a pas (GenererMenu::sansQuete()).');
        }

        $etat = $quete->etatsPersonnages()->where('personnage_id', $personnage->id)->first();

        // HORS DU PLATEAU (René, 2026-11-16 — *Kellar's Keep*, F4543 : « the heroes line up outside the door ») : le héros
        // attend devant la porte d'entrée. Il n'est sur aucune case : AVANT tout crochet de début de tour qui lirait sa
        // position, son menu se réduit à entrer — ou attendre.
        if ($etat !== null && $etat->horsPlateau() && $quete->entreeHorsPlateau()) {
            return $this->menuHorsPlateau($groupe, $quete, $personnage, $etat);
        }

        // Tour = deux créneaux (doc 03 §28) : un DÉPLACEMENT + une ACTION. On
        // n'offre que les créneaux ENCORE LIBRES, plus « Terminer le tour ».
        // Une action TERMINANTE (concentration, « Terminer le tour »)
        // pose a_joue sans consommer les deux créneaux : on la traite comme si
        // les DEUX étaient pris, sinon le menu proposait encore des actions
        // fantômes alors que le tour est fini.
        // Styles Élémentaires du Moine : la recharge se lit « au début de ton
        // tour », donc avant de bâtir le menu — sinon le joueur verrait ses
        // styles revenir seulement après avoir agi.
        if ($etat !== null) {
            $this->styles->recupererSiHorsDeVue($quete, $etat);

            // Même crochet de début de tour pour les buffs adossés à la VUE
            // (potions de rage guerrière et de peau de givre). Le menu et le
            // résolveur doivent y répondre pareil, sinon le menu annonce une
            // seconde attaque que la résolution refuse.
            $this->sorts->rythmerBuffsDeVue($quete, $etat);

            // VOILE D'OMBRE (*Cloak of Shadows*) : « at the start of the
            // spellcaster's turn, remove a shadow token ». Posé ICI, tout en haut,
            // AVANT que le menu ne lise la carte : le voile qui se dissipe ne doit
            // plus filtrer les cibles de ce même menu. L'unicité n'est pas portée
            // par `deplacement_tour` (que ce menu ne fixe pas toujours — un héros
            // bloqué ne lance aucun dé) mais par un marqueur de `capacites_tour`,
            // remis à zéro à chaque round par `ResolveurTour::ouvrirNouveauTour()`.
            if (! $etat->tombe && ! $etat->a_joue
                && $this->ordreDuTour->estSonTour($groupe, (int) $personnage->id)) {
                app(MoteurOmbre::class)->debutDeTour($groupe, $quete, $personnage, $etat);
                $quete->unsetRelation('carte');

                // FARDEAU DU PORTEUR (Talisman du Savoir maudit, 2026-10-29) : même crochet, même garde. Le jet peut faire
                // tomber le porteur : l'état est relu AVANT que le menu ne le lise.
                app(MoteurFardeau::class)->debutDeTour($groupe, $quete, $personnage, $etat);
                // REBORD DE CREVASSE (mode classique, lot E2) : « at the beginning of any turn in which a hero is in this
                // room, they must first roll » — même crochet, même garde ; il peut ramener, faire tomber ou perdre le héros.
                app(\App\Partie\Classique\Crevasse::class)->debutDeTour($groupe, $quete, $personnage, $etat);
                // L'APNÉE (mode classique, lot E2 — G0053 q. 11) : « if seven turns pass without finding a source of air, they
                // die! » — même crochet, même garde ; il peut noyer le héros.
                app(\App\Partie\Classique\Apnee::class)->debutDeTour($groupe, $quete, $personnage, $etat->fresh());
                // CHEMIN IMPOSÉ (mode classique, lot E2 — G0052 q. 6) : « You move the bearer's miniature 9 squares for the first
                // four turns » — même crochet, même garde ; le déplacement est pris, l'action reste.
                app(\App\Partie\Classique\CheminImpose::class)->debutDeTour($groupe, $quete, $personnage, $etat->fresh());
                $etat = $etat->exists ? $etat->fresh() : null;
                $etat?->refresh();
            }
        }

        // ANNEAU DE SORT (carte 2024, René 2026-11-05 : « forcer un popup ») : au premier tour, le porteur qui lance des
        // sorts DÉCLARE celui que l'anneau garde, avant tout autre geste. Même court-circuit que les sables : l'état vit
        // en COLONNE (`anneau_de_sort`), un téléphone rechargé retrouve la fenêtre.
        if ($etat !== null && ($forceAnneau = app(MoteurAnneauDeSort::class)->menuForce($groupe, $personnage, $etat)) !== null) {
            return [
                'situation' => $forceAnneau['situation'],
                'options' => $this->avecCreneaux($forceAnneau['options']),
            ];
        }

        // CHUTE DE BLOCS (livret p. 14, 2026-09-24) : « the hero then decides
        // to move ahead or move back to an empty square ». Tant que ce choix
        // n'est pas fait, RIEN D'AUTRE n'est proposé — ni se déplacer (le
        // reste de l'allonce est déjà perdu), ni agir : ce court-circuite
        // TOUTE la suite de la méthode, exactement comme le hub plus haut.
        // `piege_a_ecarter` vit en COLONNE (`ResolveurTour::resoudreEcartDuBloc()`
        // l'efface), jamais en cache : un téléphone rechargé au mauvais
        // moment doit retrouver le choix en attente, pas une carte muette.
        // SABLES MOUVANTS (*The Mage of the Mirror* p. 29, 2026-10-15) : un héros
        // ENLISÉ n'a plus aucun autre choix — abandonner les objets qu'il doit, puis, à
        // son tour suivant, se hisser de l'autre côté. Même court-circuit que la Chute
        // de blocs ci-dessous, même raison : l'état vit en COLONNE (`enlise`), un
        // téléphone rechargé retrouve le choix en attente.
        if ($etat !== null && ($forceSables = app(MoteurSables::class)->menuForce($quete, $personnage, $etat)) !== null) {
            return [
                'situation' => $forceSables['situation'],
                'options' => $this->avecCreneaux($forceSables['options']),
            ];
        }

        // LA BATAILLE (mode classique, lot E2 — First Light q. 6, « Playing the Battle ») : le tour du héros dirige un guerrier ;
        // menu forcé (`Classique\Bataille::menu()`, liste blanche que le résolveur relit).
        if ($etat !== null && $quete->estConstruite() && ! $etat->a_joue
            && ($forceBataille = app(\App\Partie\Classique\Bataille::class)->menu($quete, $personnage, $etat)) !== null) {
            return ['situation' => $forceBataille['situation'], 'options' => $this->avecCreneaux($forceBataille['options'])];
        }

        // LES PORTAILS (mode classique, lot E2 — First Light q. 2 : « they must declare a number between 1-7 ») : menu forcé, un
        // numéro par portail, gratuit (`Classique\Portails`, que le résolveur relit).
        if ($etat !== null && ! $etat->tombe && $quete->estConstruite()
            && ($numerosPortail = app(\App\Partie\Classique\Portails::class)->choix($quete, $personnage)) !== []) {
            return [
                'situation' => 'Vous passez le portail : annoncez le numéro gravé du portail où vous voulez ressortir.',
                'options' => $this->avecCreneaux(array_map(fn (int $n) => [
                    'id' => "traverser_portail_{$n}",
                    'libelle' => "Portail {$n}",
                    'type' => 'traverser_portail',
                    'parametres' => ['numero' => $n],
                ], $numerosPortail)),
            ];
        }

        // DEUX CARTES, UNE GARDÉE (mode classique, lot E2 — G1504 q. 3 A : « choose one to keep ») : menu forcé, une option par
        // carte, gratuite (`Classique\CartesAuChoix`, que le résolveur relit).
        if ($etat !== null && ! $etat->tombe && $quete->estConstruite()
            && ($cartesEnAttente = \App\Partie\Classique\CartesAuChoix::enAttente($quete, $personnage)) !== []) {
            return [
                'situation' => 'Deux cartes de trésor devant vous : gardez-en une, l\'autre retourne au paquet.',
                'options' => $this->avecCreneaux(array_map(fn (int $k) => [
                    'id' => "garder_carte_{$k}",
                    'libelle' => 'Garder : '.\App\Partie\Classique\CartesAuChoix::libelle($cartesEnAttente[$k]),
                    'type' => 'garder_carte',
                    'parametres' => ['carte' => $k],
                ], array_keys($cartesEnAttente))),
            ];
        }

        // LE LABYRINTHE (mode classique, lot E2 — G1504 q. 7 : « rolls two red dice and chooses one ») : le jet attend en base
        // (`Classique\Labyrinthe`) ; rien d'autre n'est offert tant que le dé n'est pas choisi — un choix par dé, gratuit, que le
        // résolveur revalide. Un téléphone rechargé retrouve le choix.
        if ($etat !== null && ! $etat->tombe && $quete->estConstruite()
            && ($choixLabyrinthe = app(\App\Partie\Classique\Labyrinthe::class)->choix($quete, $personnage)) !== []) {
            return [
                'situation' => 'Les tunnels du labyrinthe s\'enfoncent dans le noir : choisissez l\'un de vos deux dés.',
                'options' => $this->avecCreneaux(array_map(fn (array $c) => [
                    'id' => "sortir_labyrinthe_{$c['de']}",
                    'libelle' => "Garder le {$c['de']} — vers {$c['vers']}",
                    'type' => 'sortir_labyrinthe',
                    'parametres' => ['de' => $c['de']],
                ], $choixLabyrinthe)),
            ];
        }

        if ($etat !== null && $etat->piege_a_ecarter !== null && ! $etat->tombe
            && ($ecart = $this->optionEcartDuBloc($quete, $personnage, (array) $etat->piege_a_ecarter)) !== null) {
            return [
                'situation' => ! empty($ecart['parametres']['apres_chute'])
                    ? 'Vous vous relevez au milieu des pierres tombées : écartez-vous du bloc avant de poursuivre.'
                    : 'Le bloc de pierre s\'est refermé sur vous : vous devez vous écarter avant de poursuivre.',
                'options' => $this->avecCreneaux([$ecart]),
            ];
        }

        // VENTS DE COULOIR (*The Tower of Air* q. 12, lot H des restes, 2026-10-29) : un bouclier a posé un CHOIX EN ATTENTE — la
        // direction de la poussée. Menu forcé, comme la chute de blocs : seules les directions décidées au dé sont offertes
        // (`etat.vent_choix`, liste blanche que le résolveur revalide). Un téléphone rechargé retrouve ce choix.
        if ($etat !== null && $etat->vent_choix !== null) {
            $vent = (array) $etat->vent_choix;
            $cases = (int) ($vent['cases'] ?? 2);
            $directions = array_values(array_map('strval', (array) ($vent['directions'] ?? [])));
            $options = [];

            foreach ($directions as $direction) {
                $options[] = [
                    'id' => "pousser_vent_{$direction}",
                    'libelle' => 'Se laisser porter vers '.MoteurVents::NOMS[$direction]." ({$cases} cases)",
                    'type' => 'pousser_vent',
                    'parametres' => [
                        'direction' => $direction,
                        'cases' => $cases,
                        'directions' => $directions,
                    ],
                ];
            }

            return [
                'situation' => 'Un souffle de vent vous saisit dans le couloir : choisissez vers où il vous pousse.',
                'options' => $this->avecCreneaux($options),
            ];
        }

        // MANŒUVRE DU COMBATTANT SEUL (lettre du livret, 2026-11-12) : une manœuvre n'est pas l'activation. Son menu part
        // d'un héros LIBRE — `menuDeManoeuvre()` ne garde ensuite que ce qu'elle permet. Sans ce garde, un héros qui a déjà
        // joué son activation n'aurait aucune option à filtrer, et son « Passer la manœuvre » n'existerait pas.
        $enManoeuvre = $etat !== null && (bool) $etat->manoeuvre_arene;
        $aJoue = (bool) ($etat?->a_joue ?? false) && ! $enManoeuvre;
        $aDeplace = $aJoue || (bool) ($etat?->a_deplace ?? false);
        $aAgi = $aJoue || ((bool) ($etat?->a_agi ?? false) && ! $enManoeuvre);
        $options = [];

        // PERTE DU RELIQUAT (décision de René, 2026-10-09 : « garder la règle,
        // mais l'annoncer ») : ce qu'une ACTION ferait perdre maintenant. Nul
        // quand l'action est déjà jouée (`$aAgi` : un bonus d'attaque ne
        // confisque rien). Même formule que `marquerCreneau()` — un seul calcul.
        $perteDeplacement = $etat !== null && ! $aAgi
            ? ResolveurTour::casesPerduesParAction(
                $etat->deplacement_restant,
                $this->styles->estActiveCeTour($etat, 'deplacement_scinde'),
            )
            : 0;

        // SECONDE FRAPPE EN ATTENTE (décision de René, 2026-10-22) : bouger maintenant la fait perdre.
        // UN prédicat, lu aussi par le résolveur (`ResolveurTour::secondeFrappeEnAttente()`) : il sert
        // à l'offre d'attaque bonus ci-dessous ET à `perd_attaque_supplementaire` sur chaque mouvement.
        $secondeFrappeEnAttente = ResolveurTour::secondeFrappeEnAttente($etat);

        // ── Créneau DÉPLACEMENT (base + 1d6 lancé une fois/tour et mémorisé) ──
        // On masque « Se déplacer » quand le héros est TOTALEMENT bloqué (aucune
        // case orthogonale traversable : murs / portes fermées / figures) — sinon
        // c'était une option morte (0 case) qui forçait « Terminer le tour ». Le
        // plateau est celui du moteur (occupation identique à ResolveurTour).
        // `deplacement_interdit` (Envenimé, Immobilisé) : la clé vivait dans le
        // catalogue des conditions sans AUCUN lecteur — un héros « immobilisé »
        // se déplaçait comme si de rien n'était. Câblée le 2026-08-10, en même
        // temps que le venin des créatures de Jungles of Delthrak.
        $offreDeplacement = false;
        $destinations = null;

        // FOSSE LONGUE (*The Mage of the Mirror* p. 6) : un héros DANS la fosse ne marche pas, ne saute pas : il se hisse
        // (`optionsSortie()`, plus bas). Sa position et sa colonne `dans_la_fosse` disent la même case (`estEnFosse()`).
        $enFosse = $etat !== null && MoteurFosseLongue::estEnFosse($etat);

        if (! $aDeplace && ! $enFosse && ! $this->sorts->deplacementInterdit($personnage)) {
            $portee = $this->deplacementDuTour($personnage, $etat);

            // Déplacement FRACTIONNÉ (E1) : si le héros a DÉJÀ entamé son
            // mouvement ce tour, la portée offerte est le RESTANT ; sinon le total
            // du tour (Vent Véloce inclus, appliqué au 1er pas côté résolveur).
            // ⚠ Miroir exact de `ResolveurTour::pointsDeplacement()`, bonus de
            // la Potion de dextérité compris : une portée annoncée plus courte
            // que la portée réelle rend le bonus invisible, une portée plus
            // longue offre une destination que le résolveur refusera.
            $porteeEffective = $etat?->deplacement_restant !== null
                ? (int) $etat->deplacement_restant
                : $this->porteeDuTour($personnage, $portee['total'])['portee'];

            // LES CASES ATTEIGNABLES, décidées ICI (2026-10-10) : la manette éclaire
            // exactement cette liste et ne recalcule plus aucun parcours. Vide =
            // totalement bloqué (murs, portes closes, figures) : pas de bouton mort.
            $destinations = $this->destinationsDuTour($quete, $personnage, $etat, $porteeEffective);
            $offreDeplacement = $destinations === null || $destinations !== [];
        }

        if ($offreDeplacement) {
            $options[] = [
                'id' => 'se_deplacer',
                'libelle' => $etat?->deplacement_restant !== null ? 'Continuer à se déplacer' : 'Se déplacer',
                'type' => 'deplacement',
                'parametres' => [
                    'portee_base' => (int) $personnage->deplacement_base,
                    'base' => $portee['base'],
                    // `de` est désormais la face RÉELLEMENT tombée, jamais
                    // reconstituée (contrat §« L'Armure de plates FAIT PERDRE
                    // LE DÉ », 2026-09-24) : avant, une Armure de plates
                    // pouvait afficher « dé 3 » pour un vrai 5, ou faire
                    // disparaître le dé (`de: null`) sur un jet de 1 ou 2. Le
                    // dé compte ou non dans `portee` selon `de_annule` — il
                    // reste publié dans les deux cas, pour que l'écran le
                    // montre tomber puis, le cas échéant, le raye.
                    'de' => $portee['de'],
                    'des' => $portee['des'],                 // toutes les faces (2 avec les Bottes elfiques)
                    'de_annule' => $portee['de_annule'],      // DÉCISION : le d6 ne compte pas ce tour
                    'de_annule_par' => $portee['de_annule_par'], // nom de la pièce qui l'annule, null si le dé compte
                    // UNTHREATENED MOVEMENT (FL-Q p. 7) : DÉCISION déjà prise
                    // par le serveur — « sans menace, le dé compte 4 » — le
                    // client ne la recalcule jamais (règle du projet).
                    'sans_menace' => $portee['sans_menace'],
                    'portee' => $porteeEffective,    // cases restantes ce tour
                    // LISTE BLANCHE (contrat §« destinations ») : `[{x, y, cout}]`, les
                    // seules cases où `POST choix` accepte de finir le déplacement.
                    // `[]` seulement quand le serveur ne peut pas trancher (pas de
                    // carte, pas de position, héros à terre) — jamais `null`.
                    'destinations' => $destinations ?? [],
                ],
            ];
        }

        // FOSSE LONGUE (p. 6) : le héros dans le trou se hisse, un dé rouge. C'est SA sortie de la fosse, offerte seulement
        // tant que le déplacement du tour n'est pas pris (`optionsSortie()` le revérifie).
        if ($etat !== null && $enFosse) {
            foreach (MoteurFosseLongue::optionsSortie($quete, $personnage, $etat) as $sortie) {
                $options[] = $sortie;
            }
        }

        // Pièges DÉTECTÉS adjacents (doc 10 §4) — partagés entre créneaux :
        // Franchir une fosse = DÉPLACEMENT, Désamorcer = ACTION.
        $detectes = ($etat !== null && $etat->position_x !== null && $quete->carte !== null)
            ? $this->pieges->detectesAdjacents($quete->carte, (int) $etat->position_x, (int) $etat->position_y)
            : [];

        // Sauter par-dessus une fosse fait partie du MOUVEMENT (E3) : l'option
        // n'apparaît que s'il reste assez de points pour payer le saut.
        if (! $aDeplace && ! $enFosse && $this->pointsRestants($personnage, $etat) >= ResolveurTour::COUT_FRANCHISSEMENT) {
            // BOTTES DE LIÈVRE : « To jump over one discovered trap per turn,
            // roll anything but a black shield on 1 combat die. »
            //
            // ⚠ Elles n'écrasent pas le saut ordinaire, elles s'y AJOUTENT —
            // deux boutons, comme le *Dragon bondissant*. Le saut de Body reste
            // offert sur les fosses : la fenêtre des bottes est d'un saut par
            // tour, et un héros qui l'a dépensée doit pouvoir sauter quand même.
            // ⚠ Et elles n'élargissent la cible QUE pour leur porteur : la
            // règle des autres héros ne bouge pas d'un pouce.
            $bottes = $etat !== null
                ? $this->charges->pieceActive($personnage, MotsClesEquipement::SAUT_PIEGE_DE_COMBAT, $etat)
                : null;

            foreach ($detectes as $adjacent) {
                // FOSSE LONGUE : un saut ordinaire qui retomberait dans la MÊME fosse n'existe pas — c'est le saut par le
                // bout, offert plus bas. Le résolveur refuse la même chose (`sautCourtAtterritSurLaFosse()`, un seul prédicat).
                if ($etat !== null && MoteurFosseLongue::sautCourtAtterritSurLaFosse(
                    $quete->carte, $adjacent['x'], $adjacent['y'], (int) $etat->position_x, (int) $etat->position_y,
                )) {
                    continue;
                }

                $nomPiege = $adjacent['piege']?->nom ?? 'Piège';

                // OÙ ATTERRIR (René, 2026-11-07 : « il faudrait tout le temps choisir la destination quand on saute ») :
                // tout droit ou en diagonale, la liste blanche que le résolveur relit. Aucune case libre : aucun saut
                // offert — jamais un bouton que le résolveur refuserait faute de réception.
                $arrivees = $this->pieges->arriveesDeSaut(
                    $quete, $personnage,
                    ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y],
                    ['x' => $adjacent['x'], 'y' => $adjacent['y']],
                );

                if ($arrivees === []) {
                    continue;
                }

                if ($bottes !== null) {
                    $options[] = [
                        'id' => "franchir_bottes_{$adjacent['x']}_{$adjacent['y']}",
                        'libelle' => "{$bottes->objet?->nom} — bondir par-dessus {$nomPiege}",
                        'type' => 'franchissement',
                        'parametres' => [
                            'piege' => ['x' => $adjacent['x'], 'y' => $adjacent['y']],
                            'cout' => ResolveurTour::COUT_FRANCHISSEMENT,
                            'bottes' => $bottes->id,
                            'arrivees' => $arrivees,
                        ],
                    ];
                }

                // Fosse, et Chute de blocs tant qu'elle n'est pas tombée
                // (livret p. 14) — jamais le Piège à lances.
                if ($this->pieges->estFranchissable($adjacent['piege'])) {
                    $options[] = [
                        'id' => "franchir_{$adjacent['x']}_{$adjacent['y']}",
                        'libelle' => "Sauter par-dessus {$nomPiege} — jet de Body",
                        'type' => 'franchissement',
                        'jet' => ['attribut' => 'body', 'difficulte' => ResolveurTour::DIFFICULTE_FRANCHISSEMENT],
                        'parametres' => [
                            'piege' => ['x' => $adjacent['x'], 'y' => $adjacent['y']],
                            'cout' => ResolveurTour::COUT_FRANCHISSEMENT,
                            'arrivees' => $arrivees,
                        ],
                    ];

                    // DRAGON BONDISSANT (Moine, Style de l'Air) — « Automatically
                    // succeed when jumping over a trap. » Le même saut, sans le
                    // risque, au prix du Style de l'Air : deux boutons, parce
                    // que dépenser un style pour un saut qu'on aurait réussi
                    // doit rester un choix.
                    $dragon = $this->styles->sourceActivable($personnage, $etat, 'saut_piege_automatique');

                    if ($dragon !== null) {
                        $options[] = [
                            'id' => "franchir_dragon_{$adjacent['x']}_{$adjacent['y']}",
                            'libelle' => "{$dragon['nom']} — franchir {$nomPiege} à coup sûr",
                            'type' => 'franchissement',
                            'jet' => ['attribut' => 'body', 'difficulte' => ResolveurTour::DIFFICULTE_FRANCHISSEMENT],
                            'parametres' => [
                                'piege' => ['x' => $adjacent['x'], 'y' => $adjacent['y']],
                                'cout' => ResolveurTour::COUT_FRANCHISSEMENT,
                                'style' => 'saut_piege_automatique',
                                'arrivees' => $arrivees,
                            ],
                        ];
                    }
                }
            }
        }

        // DESCENDRE DANS UNE FOSSE OUVERTE (René, 2026-11-07 : « on devrait pouvoir tomber dans le trou si on le veut ») :
        // First Light p. 9, « you must voluntarily fall into the pit (suffering damage) and do combat with the monster from
        // in the pit ». Le pas est le MOUVEMENT du tour ; la chute fait ses dégâts ; l'action reste. Fosse ordinaire
        // seulement (la fosse longue a sa propre mécanique, `MoteurFosseLongue`). ⚠ Une fosse OCCUPÉE se descend aussi :
        // « You cannot share a square […] except when you are […] in a pit trap » (First Light p. 7) — un saut raté y
        // pose déjà le héros quelle que soit l'occupation (René, 2026-11-07 : « c'est arrivé hier »).
        if (! $aDeplace && ! $enFosse && $etat !== null && $this->pointsRestants($personnage, $etat) >= 1) {
            foreach ($detectes as $adjacent) {
                if (($adjacent['etat'] ?? null) !== MoteurPieges::ETAT_FOSSE_OUVERTE
                    || ! $this->pieges->estFosse($adjacent['piege'])
                    || isset(($quete->carte->grille['pieges'][$adjacent['index']] ?? [])['groupe_id'])) {
                    continue;
                }

                $options[] = [
                    'id' => "descendre_fosse_{$adjacent['x']}_{$adjacent['y']}",
                    'libelle' => 'Descendre dans la fosse — la chute fait mal, tu combats depuis le fond',
                    'type' => 'descente_fosse',
                    'parametres' => ['piege' => ['x' => $adjacent['x'], 'y' => $adjacent['y']]],
                ];
            }
        }

        // SAUTER DANS LA SALLE EN CONTREBAS (lot E2, G0052 q. 9 C : « A hero may jump into the room below but loses 1 Body
        // Point ») : depuis la galerie, sur une case libre de la salle qui la touche. Le MOUVEMENT du tour, comme la descente
        // dans une fosse ; la liste vient de `SalleEnContrebas::sauts()`, que le résolveur relit.
        if (! $aDeplace && ! $enFosse && $etat !== null && $this->pointsRestants($personnage, $etat) >= 1
            && ! $this->sorts->deplacementInterdit($personnage)) {
            foreach (app(\App\Partie\Classique\SalleEnContrebas::class)->sauts($quete, $etat) as $case) {
                $options[] = [
                    'id' => "sauter_contrebas_{$case['x']}_{$case['y']}",
                    'libelle' => 'Sauter dans la salle en contrebas — '.\App\Partie\Classique\SalleEnContrebas::DEGATS.' PV de Corps perdu',
                    'type' => 'saut_contrebas',
                    'parametres' => ['case' => $case],
                ];
            }
        }

        // SAUTER PAR LE BOUT D'UNE FOSSE LONGUE (F7539 p. 6) : même créneau que le saut ordinaire (MOUVEMENT), à trois
        // cases de déplacement au moins. La liste vient de `MoteurFosseLongue::sautsLongs()`, relue par le résolveur.
        if (! $aDeplace && ! $enFosse && $etat !== null) {
            foreach (MoteurFosseLongue::optionsSautLong($quete, $personnage, $etat, $this->pointsRestants($personnage, $etat)) as $saut) {
                $options[] = $saut;
            }
        }

        // SAUTER PAR-DESSUS LES SABLES MOUVANTS (F7539 p. 29) : un saut est du
        // MOUVEMENT, comme celui d'une fosse — offert seulement depuis une case voisine,
        // avec une case de réception libre en face et de quoi payer les cases traversées.
        // La liste vient de `MoteurSables::sauts()`, que le résolveur relit pour
        // revalider : le menu ne propose jamais ce que le résolveur refusera.
        if (! $aDeplace && ! $enFosse && $etat !== null && ! $this->sorts->deplacementInterdit($personnage)) {
            foreach (app(MoteurSables::class)->optionsDeSaut($quete, $personnage, $etat, $this->pointsRestants($personnage, $etat)) as $saut) {
                $options[] = $saut;
            }
        }

        // Attaque BONUS : la Potion d'héroïsme et le Fléau des Orques posent
        // `attaque_supplementaire`, une seconde frappe au-delà du créneau
        // d'action. `ResolveurTour` l'acceptait déjà (`$bonusHeroisme`) mais le
        // MENU ne la proposait pas — et le contrôleur refuse toute option
        // absente du dernier menu : l'effet de la potion était donc
        // inatteignable par le jeu normal. Même traitement que la Réserve
        // arcanique du magicien, plus bas. Le prédicat est celui du résolveur.
        $bonusAttaqueDisponible = $secondeFrappeEnAttente;

        // La phrase de la seconde frappe, posée par le bloc ACTION ci-dessous quand la frappe y est
        // ouverte ; `null` sinon, et le menu garde sa phrase ordinaire.
        $situationSecondeFrappe = null;

        // `action_interdite` (Paralysé, Évanescent) : le pendant de
        // `deplacement_interdit`. ⚠ Il ne gardait QUE le bloc des sorts jusqu'au
        // 2026-08-14 — un héros Paralysé attaquait, fouillait et désamorçait
        // normalement, et n'était privé que de sa magie. Constaté en partie
        // réelle : Alaric, paralysé par la Flamme hypnotique d'une coéquipière,
        // a tué un gobelin de son tour. La règle était pourtant écrite dans le
        // docblock d'`actionInterdite()` — « attaquer, fouiller, désamorcer,
        // lancer » — et dans la condition elle-même.
        //
        // Un Évanescent, lui, MARCHE encore et ouvre les portes : c'est tout
        // l'intérêt du sort, et c'est pourquoi la garde porte sur l'ACTION et
        // jamais sur le déplacement.
        $actionInterdite = $this->sorts->actionInterdite($personnage);

        // INVISIBILITÉ (Spells of Protection, 2026-10-06) : « you may not
        // attack » — rien de plus, à la différence d'`$actionInterdite`. Le
        // filtre des options d'attaque n'est PAS ici : il est posé une seule
        // fois, sur le menu entier, dans {@see generer()}. Ce commentaire ne
        // reste que pour dire où il n'est pas.

        // ── JETER (créneau INTERACTION, GRATUIT — révision René 2026-09-17) ──
        // « Jeter des items ne prend pas d'action, permettant d'en jeter
        // plusieurs dans le même tour. » `ResolveurTour::creneauOption()`
        // range déjà `jeter` en `interaction` : ce qui manquait ici, c'est de
        // sortir l'option de la garde `! $aAgi` du créneau ACTION ci-dessous.
        //
        // ⚠ Piège nommé par le plan : rester dans ce bloc rendrait le geste
        // gratuit pour le RÉSOLVEUR mais INVISIBLE au menu dès que le héros a
        // agi — une gratuité pour rien, alors que c'est justement APRÈS avoir
        // agi qu'on veut encore pouvoir se délester (le sac plein qui bloque
        // un ramassage se découvre après avoir frappé, pas avant).
        //
        // ⚠ La leçon d'`actionner_levier` (retiré des créneaux gratuits le
        // 2026-08-24 : un jet RETENTABLE sans coût se relance à l'infini dans
        // le même tour) NE S'APPLIQUE PAS ici : jeter RETIRE une pièce du sac
        // à CHAQUE geste, la suite est donc FINIE et DÉCROISSANTE — se
        // répéter est le but voulu de la règle, pas la faille que le levier
        // avait ouverte.
        $lignesInventaire = $etat !== null && $etat->position_x !== null
            ? $personnage->inventaire()->with('objet')->orderBy('id')->get()
            : collect();

        // ⚠ PAS `=== 'sac'` : une potion ou un parchemin vit en
        // `emplacement === 'consommable'` et serait sinon exclu des deux
        // gestes — précisément le cas d'usage du plan (« la potion du
        // barbare rejoint le magicien »). Chargée UNE seule fois : sert aussi
        // à « échanger » dans le créneau ACTION plus bas.
        $lignesJetables = $lignesInventaire->filter(fn ($l) => $l->objet !== null
            && ! in_array($l->emplacement, Equipement::SLOTS, true));

        if ($lignesJetables->isNotEmpty() && ! $actionInterdite
            && $etat !== null && $etat->position_x !== null) {
            $options[] = [
                'id' => 'jeter',
                'libelle' => 'Jeter un objet — définitif',
                'type' => 'jeter',
                'parametres' => [
                    'objets' => $lignesJetables->map(fn ($l) => [
                        'cle' => "objet:{$l->id}",
                        'inventaire_id' => (int) $l->id,
                        'nom' => $l->objet->nom,
                        // Publiée sur CHAQUE entrée (René 2026-09-17) : le
                        // payload affichait « ×3 » et détruisait un seul
                        // exemplaire — `quantite` est désormais le nombre
                        // réel, et sert aussi de `max` au palier de saisie.
                        'quantite' => (int) $l->quantite,
                    ])->values()->all(),
                ],
            ];
        }

        // ── DÉSARMER UN PIÈGE D'EMBRASEMENT en DÉFAUSSANT UN SORT (Magic
        // Reference Chart, Wizards of Morcar, relu à l'image 2026-10-08) : « If
        // a hero in the room with a Fireburst token discards a Tempest spell or
        // any Water Spell, the trap is disarmed. » « Discards » : un geste
        // GRATUIT, rangé en `interaction` comme jeter (`ResolveurTour::
        // creneauOption()`) — ni un lancer, ni l'action du tour. Une option
        // PAR (jeton, sort) LÉGAL, et seulement ceux-là : le serveur ne publie
        // que ce que le résolveur acceptera (`jetonsEmbrasementLegaux()` et le
        // pivot `disponible` sont revalidés à l'identique à la résolution).
        if ($quete !== null && $etat !== null && $etat->position_x !== null && ! $actionInterdite) {
            foreach ($this->pieges->jetonsEmbrasementLegaux($quete, $etat) as $jeton) {
                foreach ($personnage->sorts()->orderBy('sorts.id')->get() as $sort) {
                    if (! (bool) $sort->pivot->disponible || ! MoteurPieges::sortDesarmeEmbrasement($sort)) {
                        continue;
                    }

                    $options[] = [
                        'id' => "desarmer_embrasement_{$jeton['index']}_{$sort->id}",
                        'libelle' => "Désarmer le piège d'embrasement — défausser {$sort->nom}",
                        'type' => 'desarmer_embrasement',
                        'parametres' => [
                            'piege_index' => $jeton['index'],
                            'piege' => ['x' => $jeton['x'], 'y' => $jeton['y']],
                            'sort_id' => (int) $sort->id,
                        ],
                    ];
                }
            }
        }

        // ── Créneau ACTION (attaque, relever, désamorçage, sorts, fouille) ──
        if ((! $aAgi || $bonusAttaqueDisponible) && ! $actionInterdite
            && $etat !== null && $etat->position_x !== null) {
            // DUAL-WIELDING (règle de René, 2026-08-12) : un héros peut tenir
            // DEUX armes à une main, et la seconde n'apporte aucun dé — elle
            // apporte un CHOIX. Depuis 2026-09-18 (René, doc contrat-api
            // « Équiper, ranger et attaquer passent au sous-choix ») ce choix
            // n'est plus deux OPTIONS (`attaquer` / `attaquer_secondaire`) : une
            // seule option `attaquer` porte `parametres.armes[]`, une entrée
            // par arme en main — le patron du 2026-09-01 (« l'option ne doit
            // pas ÊTRE l'arme, elle doit PORTER la liste des armes »).
            //
            // ⚠ `cibles` reste PAR ENTRÉE, et c'est mécanique, pas du
            // mimétisme : l'arbalète voit toute la salle, l'épée touche ses
            // quatre voisines, l'épée longue ajoute les diagonales
            // (`attaque_diagonale`). Une liste commune au niveau de l'option
            // offrirait, avec la dague, une cible que seule la hallebarde
            // atteint — `ResolveurTour::resoudreAttaque()` revalide donc la
            // cible contre LES `cibles` DE L'ENTRÉE choisie, pas contre une
            // liste de l'option.
            $armes = $this->equipement->armesEnMain($personnage);
            $mainsNues = $armes === [];
            $armePrincipale = $armes[0]->objet ?? null;

            // Mains nues : une seule passe, sans arme — le Moine frappe ainsi,
            // et n'importe qui peut toujours cogner.
            $lignesArmes = $mainsNues ? [null] : $armes;
            $ciblesParArme = [];
            $armesAAttaquer = [];
            $armesALancer = [];

            foreach ($lignesArmes as $ligneArme) {
                $arme = $ligneArme?->objet;
                $slot = $ligneArme?->emplacement ?? 'arme_principale';
                $cibles = $this->ciblesPourArme($quete, $etat, $personnage, $arme);
                $ciblesParArme[$slot] = $cibles;

                $entree = [
                    'cle' => "arme:{$slot}",
                    'slot' => $slot,
                    'nom' => $arme->nom ?? 'Mains nues',
                    // Dés RÉELS avec CETTE arme (`desAttaqueAvec()`) : la
                    // colonne `des_attaque` du héros ne connaît que la main
                    // droite depuis le dual-wielding, publier la valeur par
                    // arme est ce qui évite à la manette de la re-dériver.
                    'des_attaque' => $this->equipement->desAttaqueAvec($personnage, $ligneArme),
                ];

                if ($cibles['attaquer'] !== []) {
                    $armesAAttaquer[] = [...$entree, 'cibles' => $cibles['attaquer']];
                }

                if ($cibles['lancer'] !== []) {
                    $armesALancer[] = [...$entree, 'cibles' => $cibles['lancer']];
                }
            }

            // ⚠ Le sous-choix ne s'ouvre QUE s'il y a vraiment un choix à
            // faire (doc contrat-api : « attaquer AVEC DEUX ARMES ») — mains
            // nues ou une seule arme en main restent la forme HISTORIQUE,
            // `parametres.arme` + `parametres.cibles` À PLAT sur l'option,
            // sans `cle` à fournir : la « profondeur suit la donnée » vaut
            // aussi d'un niveau à l'autre, pas seulement pour le ciblage.
            // `resoudreAttaque()` lit d'ailleurs déjà les deux formes.
            if (count($armesAAttaquer) === 1) {
                $options[] = [
                    'id' => 'attaquer',
                    'libelle' => 'Attaquer',
                    'type' => 'attaque',
                    'lancer' => false,
                    'parametres' => ['arme' => $armesAAttaquer[0]['slot'], 'cibles' => $armesAAttaquer[0]['cibles']],
                ];
            } elseif ($armesAAttaquer !== []) {
                $options[] = [
                    'id' => 'attaquer',
                    'libelle' => 'Attaquer',
                    'type' => 'attaque',
                    'lancer' => false,
                    'parametres' => ['armes' => $armesAAttaquer],
                ];
            }

            if (count($armesALancer) === 1) {
                $options[] = [
                    'id' => 'lancer',
                    // Une seule arme jetable : pas d'ambiguïté, le libellé la
                    // NOMME directement (comme avant le dual-wielding).
                    'libelle' => "Lancer {$armesALancer[0]['nom']} (perdue)",
                    'type' => 'attaque',
                    'lancer' => true,
                    'parametres' => ['arme' => $armesALancer[0]['slot'], 'cibles' => $armesALancer[0]['cibles']],
                ];
            } elseif ($armesALancer !== []) {
                $options[] = [
                    'id' => 'lancer',
                    // Lancer PERD l'arme : le libellé doit le dire — jamais
                    // habillé par l'IA — sinon le joueur se retrouve les mains
                    // vides sans l'avoir voulu. Générique ici (deux armes
                    // jetables à la fois), le nom de CHACUNE reste sur son
                    // entrée.
                    'libelle' => 'Lancer une arme (perdue)',
                    'type' => 'attaque',
                    'lancer' => true,
                    'parametres' => ['armes' => $armesALancer],
                ];
            }

            // Les capacités qui frappent (Furie, Force de la Montagne) partent
            // de la PREMIÈRE arme en main — la main droite s'il y en a une.
            $cibles = $ciblesParArme[array_key_first($ciblesParArme)] ?? ['attaquer' => [], 'lancer' => []];

            // FURIE (Berserker) — « As an action, you may lose up to 2 Body
            // Points to immediately make an attack. Add additional Attack dice
            // equal to the number of Body Points you lose. »
            //
            // « Up to 2 » est un vrai choix, donc une option par montant : le
            // joueur doit pouvoir payer 1 quand il ne peut plus payer 2. Elles
            // portent le type `attaque`, ce qui leur donne gratuitement la
            // feuille de ciblage, la liste blanche des cibles et le créneau
            // d'action — une Furie reste une attaque, simplement payée.
            //
            // ⚠ Rien au-dessus de `pv_body - 1` : voir `payerLaFurie()`, on ne
            // s'assomme pas soi-même avant de frapper.
            if ($cibles['attaquer'] !== []
                && $this->capacites->disponible($personnage, $etat, 'sacrifice_pv_pour_des')) {
                $noeud = $this->capacites->noeud($personnage, 'sacrifice_pv_pour_des');
                $plafond = min((int) ($noeud->effet['max'] ?? 2), (int) $personnage->pv_body - 1);

                for ($pv = 1; $pv <= $plafond; $pv++) {
                    $options[] = [
                        'id' => "furie_{$pv}",
                        'libelle' => "Furie — sacrifier {$pv} PV pour +{$pv} dé".($pv > 1 ? 's' : ''),
                        'type' => 'attaque',
                        'lancer' => false,
                        'parametres' => ['furie' => $pv, 'cibles' => $cibles['attaquer']],
                    ];
                }
            }

            // FRÉNÉSIE SANGUINAIRE (Berserker) — « a single sweeping attack
            // against all monsters adjacent AND diagonal to you ». Aucune cible
            // à choisir : elle prend tout ce qui touche le héros, d'où un type
            // à part et pas de `parametres.cibles`. Offerte seulement s'il y a
            // quelque chose à balayer — sinon c'est un bouton qui gaspille une
            // capacité « once per quest » sur du vide.
            $balayee = $this->styles->sourceActivable($personnage, $etat, 'attaque_balayee');

            // « Make one UNARMED attack » (Œil du Cyclone) : sans cette garde,
            // le Moine armé verrait un bouton que le résolveur refuse.
            if ($balayee !== null
                && (empty($balayee['effet']['mains_nues']) || $mainsNues)) {
                $diagonales = (bool) ($balayee['effet']['diagonales'] ?? true);

                // Recompté avec la portée de la CAPACITÉ, jamais avec celle de
                // l'arme : le balayage touche les diagonales même à la dague.
                $balayees = $quete->instancesMonstres()
                    ->where('etat', 'actif')
                    ->where('revele', true)
                    ->with('monstre')
                    ->get()
                    ->reject(fn (InstanceMonstre $i) => app(MoteurOmbre::class)->contientMonstre($quete, $i))
                    ->reject(fn (InstanceMonstre $i) => app(MoteurDormants::class)->estIntouchable($i))
                    ->reject(fn (InstanceMonstre $i) => app(MoteurSorts::class)->terrorisePour($i, $personnage))
                    ->filter(fn (InstanceMonstre $i) => $i->position_x !== null
                        && self::monstreAuContact($i, (int) $etat->position_x, (int) $etat->position_y, $diagonales))
                    ->count();

                if ($balayees > 0) {
                    $options[] = [
                        'id' => 'frappe_balayee',
                        'libelle' => "{$balayee['nom']} — frapper ".($balayees > 1 ? "les {$balayees} ennemis au contact" : "l'ennemi au contact"),
                        'type' => 'attaque_balayee',
                    ];
                }
            }

            // STYLE DU FEU (Moine) — les deux techniques verrouillées jusqu'à
            // ce que l'Air, la Terre et l'Eau soient tombés. `sourceActivable`
            // porte le verrou : ici, il suffit de proposer.
            $rayon = $this->styles->sourceActivable($personnage, $etat, 'rayon');

            if ($rayon !== null) {
                foreach ($this->directionsDeRayon($quete, $etat) as $direction => $ennemis) {
                    [, , $libelleDirection] = ResolveurTour::DIRECTIONS_RAYON[$direction];

                    $options[] = [
                        'id' => "rayon_{$direction}",
                        'libelle' => "{$rayon['nom']} — rayon {$libelleDirection} ({$ennemis} ennemi".($ennemis > 1 ? 's' : '').')',
                        'type' => 'rayon',
                        'parametres' => ['direction' => $direction],
                    ];
                }
            }

            // FLÈCHE TRAVERSANTE (elfe, Œil — lot A, 2026-10-23) : un tir de l'arme à distance EN MAIN, dans une
            // direction qui porte au moins un ennemi. Géométrie et décompte de `Rayon` (`TirTraversant::directions()`), une
            // option par direction, aucune cible à choisir. Garde de l'arme : `Equipement::armeDistanceEnMain()`,
            // le même prédicat que le résolveur.
            $arcEnMain = $this->equipement->armeDistanceEnMain($personnage);

            if ($arcEnMain !== null && $this->talents->disponible($personnage, $etat, 'tir_traversant')) {
                foreach ($this->tirTraversant->directions($quete, $etat, $arcEnMain) as $direction => $ennemis) {
                    [, , $libelleDirection] = Rayon::DIRECTIONS[$direction];

                    $options[] = [
                        'id' => "fleche_{$direction}",
                        'libelle' => "Flèche traversante — tir {$libelleDirection} ({$ennemis} ennemi".($ennemis > 1 ? 's' : '').')',
                        'type' => 'tir_traversant',
                        'parametres' => ['direction' => $direction],
                    ];
                }
            }

            // TOUCHER DU BRASIER : « any one ADJACENT enemy » — le contact du
            // héros, jamais la portée de son arme. On repart donc des cibles
            // « à mains nues », qui sont exactement les quatre voisines.
            $auContact = array_values(array_filter(
                $this->ciblesPourArme($quete, $etat, $personnage, null)['attaquer'],
                static fn (array $cible) => empty($cible['distance']),
            ));

            $brasier = $auContact !== []
                ? $this->styles->sourceActivable($personnage, $etat, 'degat_differe')
                : null;

            if ($brasier !== null) {
                $options[] = [
                    'id' => 'toucher_brasier',
                    'libelle' => "{$brasier['nom']} — brûler un ennemi au contact",
                    'type' => 'degat_differe',
                    'parametres' => ['cibles' => $auContact],
                ];
            }

            // FORCE DE LA MONTAGNE (Moine, Style de la Terre) — « Roll 2
            // additional Attack dice on an unarmed attack. » Une option
            // d'attaque de plus, comme la Furie : le type `attaque` lui donne la
            // feuille de ciblage et la liste blanche, `parametres.style` porte
            // la technique. À mains nues seulement, donc jamais offerte armé.
            // « à mains nues » = AUCUNE des deux mains armée (un bouclier ne
            // compte pas : il ne frappe pas).
            $poing = $mainsNues
                ? $this->styles->sourceActivable($personnage, $etat, 'bonus_des_attaque_mains_nues')
                : null;

            if ($poing !== null && $cibles['attaquer'] !== []) {
                $bonus = (int) ($poing['effet']['valeur'] ?? 2);

                $options[] = [
                    'id' => 'style_poing',
                    'libelle' => "{$poing['nom']} — frapper à mains nues (+{$bonus} dés)",
                    'type' => 'attaque',
                    'lancer' => false,
                    'parametres' => [
                        'style' => 'bonus_des_attaque_mains_nues',
                        'cibles' => $cibles['attaquer'],
                    ],
                ];
            }

            // SECONDE FRAPPE EN ATTENTE (décision de René, 2026-10-22) : la phrase dit ce que le menu
            // OFFRE, pas ce que la règle permet. « offerte » seulement si une frappe `attaque` est au
            // menu, et jamais si le filtre d'invisibilité de `generer()` la retirera (même prédicat que
            // le résolveur, `raisonAttaqueInterdite()`). Une cible abattue par la première frappe ne
            // laisse donc pas la phrase promettre un bouton qui n'existe pas.
            if ($bonusAttaqueDisponible) {
                $raisonRefus = $this->sorts->raisonAttaqueInterdite($personnage);
                $frappeOfferte = $raisonRefus === null
                    && collect($options)->contains(fn (array $option) => ResolveurTour::estSecondeFrappe($option));

                $situationSecondeFrappe = $frappeOfferte
                    ? 'Une attaque supplémentaire vous est offerte ce tour.'
                    : ($raisonRefus ?? 'Aucune cible à portée pour ton attaque supplémentaire.');
            }

            // Tout ce qui suit est une action ORDINAIRE : hors bonus d'attaque, le créneau doit encore
            // être libre. Pendant une seconde frappe, le filtre de FIN de menu retire ce qui coûte
            // l'action ; il ne retire pas le reste. Aucun retour anticipé ici : l'objet gratuit, les
            // portes, l'oracle, la libération et la retraite restent offerts, comme après une action.
            //
            // Attaquer les REJETONS accrochés (Jungles of Delthrak, règle de
            // retrait précisée par René le 2026-08-10) : « un héros portant des
            // jetons peut les attaquer, et un héros adjacent à un autre héros
            // portant des jetons peut les attaquer aussi, en ciblant le JETON et
            // non le joueur ».
            //
            // Donc SOI-MÊME (distance 0) ou un voisin au CONTACT (distance 1) —
            // jamais à distance : on arrache une bestiole accrochée, on ne la
            // tire pas d'une salle à l'autre.
            $porteurs = $quete->etatsPersonnages()
                ->where('jetons_rejeton', '>', 0)
                ->whereNotNull('position_x') // hors du plateau (mode classique) : ni soi, ni compagnon au contact
                ->with('personnage')
                ->get()
                ->filter(fn ($p) => (int) $p->personnage_id === (int) $etat->personnage_id
                    || Grille::sontAdjacentes(
                        (int) $p->position_x, (int) $p->position_y,
                        (int) $etat->position_x, (int) $etat->position_y,
                        carte: $quete->carte,
                    ));

            foreach ($porteurs as $porteur) {
                $soi = (int) $porteur->personnage_id === (int) $etat->personnage_id;

                $options[] = [
                    'id' => "detacher_rejetons_{$porteur->personnage_id}",
                    'libelle' => $soi
                        ? "Arracher tes rejetons (×{$porteur->jetons_rejeton})"
                        : "Arracher les rejetons de {$porteur->personnage?->nom} (×{$porteur->jetons_rejeton})",
                    'type' => 'detacher_rejetons',
                    'parametres' => ['personnage_id' => (int) $porteur->personnage_id],
                ];
            }

            // LIBÉRER DES ENTRAVES — *Étreinte des Ronces* (carte *Creeping
            // Grasp*) : « The targeted hero OR ANOTHER ADJACENT HERO can spend
            // an action to destroy the vines, freeing the ensnared hero. »
            //
            // ⚠ Soi-même OU un voisin, et c'est ce qui rend la carte jouable :
            // un héros entravé seul n'est pas condamné, il paie son action ;
            // entouré, un compagnon le tire de là sans que lui perde la sienne.
            // Même forme que `soin_allie` — UNE option qui porte ses cibles,
            // jamais une par voisin (`parametres.cibles` EST la liste blanche).
            $entraves = $quete->etatsPersonnages()
                ->with('personnage')
                ->get()
                ->filter(fn ($e) => $e->personnage !== null
                    && ! $e->tombe
                    && $e->position_x !== null
                    && ((int) $e->personnage_id === (int) $etat->personnage_id || Grille::sontAdjacentes(
                        (int) $e->position_x, (int) $e->position_y,
                        (int) $etat->position_x, (int) $etat->position_y,
                        carte: $quete->carte,
                    ))
                    && $this->sorts->entravesLiberables($e->personnage)->isNotEmpty())
                ->values();

            // ATTAQUER LES LIENS — *Strands of Binding* (High Mage) : des liens à
            // 1 PV et 4 dés de défense, qu'on ATTAQUE au lieu de les « détruire »
            // d'une action gratuite. Même forme : UNE option qui porte ses cibles.
            $ligotes = $quete->etatsPersonnages()
                ->with('personnage')
                ->get()
                ->filter(fn ($e) => $e->personnage !== null
                    && ! $e->tombe
                    && $e->position_x !== null
                    && ((int) $e->personnage_id === (int) $etat->personnage_id || Grille::sontAdjacentes(
                        (int) $e->position_x, (int) $e->position_y,
                        (int) $etat->position_x, (int) $etat->position_y,
                        carte: $quete->carte,
                    ))
                    && $this->sorts->liensDe($e->personnage) !== null)
                ->values();

            if ($ligotes->isNotEmpty()) {
                $options[] = [
                    'id' => 'attaquer_liens',
                    'libelle' => 'Trancher les liens magiques',
                    'type' => 'attaquer_liens',
                    'parametres' => [
                        'cibles' => $ligotes->map(fn ($e) => [
                            'id' => (int) $e->personnage_id,
                            'nom' => (string) $e->personnage->nom,
                            'soi' => (int) $e->personnage_id === (int) $personnage->id,
                        ])->values()->all(),
                    ],
                ];
            }

            if ($entraves->isNotEmpty()) {
                $options[] = [
                    'id' => 'liberer_entraves',
                    'libelle' => 'Détruire les entraves',
                    'type' => 'liberer_entraves',
                    'parametres' => [
                        'cibles' => $entraves->map(fn ($e) => [
                            'id' => (int) $e->personnage_id,
                            'nom' => (string) $e->personnage->nom,
                            'soi' => (int) $e->personnage_id === (int) $personnage->id,
                        ])->values()->all(),
                    ],
                ];
            }

            // `soin_allie` (Ballade apaisante du barde, Appel au ralliement du
            // chevalier) : 1d6 PV à un héros AU CONTACT, une fois par quête.
            //
            // ⚠ Une seule option qui PORTE SES CIBLES, jamais une par voisin :
            // c'est la règle du ciblage en deux temps (`parametres.cibles` EST
            // la liste blanche que le résolveur revalide). Le blessé le plus
            // bas d'abord — c'est lui qu'on vient soigner.
            if ($this->talents->disponible($personnage, $etat, 'soin_allie')) {
                $blesses = $quete->etatsPersonnages()
                    ->where('personnage_id', '!=', $personnage->id)
                    ->with('personnage')
                    ->get()
                    ->filter(fn ($e) => $e->position_x !== null
                        && Grille::sontAdjacentes(
                            (int) $e->position_x, (int) $e->position_y,
                            (int) $etat->position_x, (int) $etat->position_y,
                            carte: $quete->carte,
                        )
                        && $e->personnage !== null
                        && (int) $e->personnage->pv_body < (int) $e->personnage->pv_body_max)
                    ->sortBy(fn ($e) => (int) $e->personnage->pv_body)
                    ->values();

                if ($blesses->isNotEmpty()) {
                    $options[] = [
                        'id' => 'soigner_allie',
                        'libelle' => 'Soigner un compagnon à ton contact (1d6 PV)',
                        'type' => 'soin_allie',
                        'parametres' => [
                            'cibles' => $blesses->map(fn ($e) => [
                                'id' => (int) $e->personnage_id,
                                'nom' => (string) $e->personnage->nom,
                                'pv_body' => (int) $e->personnage->pv_body,
                                'pv_body_max' => (int) $e->personnage->pv_body_max,
                                'tombe' => (bool) $e->tombe,
                            ])->values()->all(),
                        ],
                    ];
                }
            }

            // HURLEMENT (barbare, Terreur) et MOT DE POUVOIR (barde, Verbe) — lot A, 2026-10-23 : le monstre perd son
            // prochain tour, par la condition `saute_tour` de Tempête. Une option PAR PORTÉE, jamais une par monstre :
            // `contact` n'a rien à choisir (tous ceux à ton contact), `vue` porte la liste blanche des monstres vus.
            // `SauteTourMonstre` est le seul point de passage des deux listes ; le résolveur les relit.
            if ($this->talents->disponible($personnage, $etat, 'saute_tour_monstre', ['cible' => 'contact'])
                && $this->sauteTour->auContact($quete, $etat)->isNotEmpty()) {
                $options[] = [
                    'id' => 'hurler',
                    'libelle' => 'Hurlement — les monstres à ton contact perdent leur prochain tour',
                    'type' => 'saute_tour_monstre',
                    'parametres' => ['portee' => 'contact'],
                ];
            }

            if ($this->talents->disponible($personnage, $etat, 'saute_tour_monstre', ['cible' => 'vue'])) {
                $vus = $this->sauteTour->vus($quete, $etat, $personnage);

                if ($vus->isNotEmpty()) {
                    $options[] = [
                        'id' => 'mot_de_pouvoir',
                        'libelle' => 'Mot de pouvoir — un monstre que tu vois perd son prochain tour',
                        'type' => 'saute_tour_monstre',
                        'parametres' => [
                            'portee' => 'vue',
                            'cibles' => $vus->map(fn (InstanceMonstre $i) => [
                                'id' => (int) $i->id,
                                'type' => 'monstre',
                                'nom' => $i->nomAffiche(),
                            ])->values()->all(),
                        ],
                    ];
                }
            }

            // Relever un allié TOMBÉ adjacent (doc 03 §48) : une ACTION (créneau
            // d'action depuis le 2026-10-09, décision de René) — le héros peut
            // encore se déplacer avant ou après, et `perd_deplacement` annonce ce
            // que l'action lui confisque s'il a entamé son mouvement.
            // ARÈNE (René, 2026-11-10) : « Relever » n'existe pas — un mort est hors jeu jusqu'à la fin du combat
            // (F9528 p. 12). Seuls les soins le préviennent. Même prédicat que `ResolveurTour::resoudreRelever()`.
            $allies = (bool) $quete->groupe?->estEnTournoi() ? collect() : $quete->etatsPersonnages()
                ->where('tombe', true)
                ->where('personnage_id', '!=', $personnage->id)
                ->with('personnage')
                ->get()
                ->filter(fn ($e) => $e->position_x !== null
                    && Grille::sontAdjacentes(
                        (int) $e->position_x, (int) $e->position_y,
                        (int) $etat->position_x, (int) $etat->position_y,
                        carte: $quete->carte,
                    ));

            foreach ($allies as $allie) {
                // §2.17 — un tombé n'occupe PAS sa case (règle assumée : on
                // l'enjambe), donc une autre figure a pu s'y installer. Dans ce
                // cas `ResolveurTour::resoudreRelever` refuse (« une autre
                // figure occupe sa case ») : ne proposons pas une action que le
                // moteur rejettera à coup sûr. Constaté en partie réelle — un
                // monstre campait sur le corps et le bouton restait cliquable,
                // échouant à chaque fois sans issue.
                // ⚠ La question est « une AUTRE figure s'y tient-elle ? », pas « la case est-elle
                // praticable ? » : un héros enlisé gît sur une case de sable, qui ne se traverse pas
                // (`bloque_mouvement`) — `estTraversable()` le déclarait injoignable à jamais.
                $libre = ! FabriqueGrille::pour($quete, exceptPersonnageId: (int) $allie->personnage_id)
                    ->estOccupeeParFigure((int) $allie->position_x, (int) $allie->position_y);

                if (! $libre) {
                    continue;
                }

                // MODE CLASSIQUE (lot H1c, *Jungles of Delthrak* F9907 p. 8, Heroic — Story renvoie à la même règle) :
                // « Another hero can use an action to administer a healing potion to an incapacitated hero if they are on
                // or adjacent to the incapacitated hero's equipment tile, so long as neither hero is adjacent to a
                // monster. » Pas de « relever » sans potion — un écart du projet, que le classique n'a pas (Q1). Une
                // option par potion de soin du sac ; aucune au contact d'un monstre. Liste que le résolveur revalide.
                if ($groupe->estClassique()) {
                    if (! self::aucunMonstreAuContact($quete, [
                        ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y],
                        ['x' => (int) $allie->position_x, 'y' => (int) $allie->position_y],
                    ])) {
                        continue;
                    }
                    foreach (self::potionsDeSoin($personnage, $allie->personnage, $this->equipement) as $ligne) {
                        $options[] = [
                            'id' => "relever_{$allie->personnage_id}_{$ligne->id}",
                            'libelle' => "Faire boire « {$ligne->objet->nom} » à {$allie->personnage->nom}",
                            'type' => 'relever',
                            'cible_personnage_id' => (int) $allie->personnage_id,
                            'parametres' => ['inventaire_id' => (int) $ligne->id],
                        ];
                    }

                    continue;
                }

                $options[] = [
                    'id' => "relever_{$allie->personnage_id}",
                    'libelle' => "Relever {$allie->personnage->nom}",
                    'type' => 'relever',
                    'cible_personnage_id' => (int) $allie->personnage_id,
                ];
            }

            // Désamorcer un piège détecté (Nain / trousse à outils).
            if ($detectes !== [] && $this->pieges->peutDesamorcer($personnage)) {
                foreach ($detectes as $adjacent) {
                    // Une fosse OUVERTE ne se désamorce pas : le trou reste.
                    if ($adjacent['etat'] !== MoteurPieges::ETAT_DETECTE) {
                        continue;
                    }

                    // FOSSE DES TÉNÈBRES (Against the Ogre Horde p. 5) :
                    // « Pits of darkness cannot be disarmed » — `desarmable`
                    // (colonne jusque-là lue seulement par GuideController)
                    // devient ici une vraie garde : jamais d'option sur un
                    // piège qui en vaut `'non'`.
                    // Lot K5d : la décision de `MoteurPieges::desarmable()` (carte OU drapeau de la quête).
                    if (! $adjacent['desarmable']) {
                        continue;
                    }

                    $nomPiege = $adjacent['piege']?->nom ?? 'Piège';

                    // LAME BALANÇOIRE (p. 5) : procédure de désamorçage PROPRE
                    // à ce piège, lue sur `effet.desarmage_special` — jamais le
                    // jet de Body de la trousse ordinaire. `nain` réussit
                    // automatiquement (« may automatically disarm […] once it
                    // has been discovered »), tout autre héros habilité lance
                    // UN SEUL dé de combat (voir
                    // `ResolveurTour::resoudreDesamorcage()`).
                    if (data_get($adjacent['piege']?->effet, 'desarmage_special') === MoteurPieges::DESARMAGE_LAME_BALANCIERE) {
                        $automatique = $personnage->classe === 'nain';
                        $options[] = [
                            'id' => "desamorcer_{$adjacent['x']}_{$adjacent['y']}",
                            'libelle' => $automatique
                                ? "Désamorcer {$nomPiege} (automatique — Nain)"
                                : "Désamorcer {$nomPiege} — 1 dé de combat (bouclier = réussite, crâne = déclenche)",
                            'type' => 'desamorcage',
                            'parametres' => ['piege' => ['x' => $adjacent['x'], 'y' => $adjacent['y']]],
                        ];

                        continue;
                    }

                    $options[] = [
                        'id' => "desamorcer_{$adjacent['x']}_{$adjacent['y']}",
                        'libelle' => "Désamorcer {$nomPiege} — jet de Body",
                        'type' => 'desamorcage',
                        'jet' => ['attribut' => 'body', 'difficulte' => ResolveurTour::DIFFICULTE_DESAMORCAGE],
                        'parametres' => ['piege' => ['x' => $adjacent['x'], 'y' => $adjacent['y']]],
                    ];
                }
            }

            // FOURNAISE (salle dangereuse désarmable, Spirit Queen's Torment q. 13 note A : « A hero can disarm the furnace
            // as if it were a trap ») : la MÊME couture que le piège — un héros qui peut désamorcer, au contact du meuble,
            // reçoit l'option `desamorcage`, résolue par `ResolveurTour::resoudreDesamorcageSalle()`. Le libellé suit la
            // procédure réelle (`jetDesamorcage()`) : un dé de combat pour le Nain et l'Explorateur, un jet de Body sinon.
            if ($etat !== null && $etat->position_x !== null && $quete->carte !== null && $this->pieges->peutDesamorcer($personnage)) {
                $sansOutils = in_array($personnage->classe, MoteurPieges::SANS_OUTILS, true);

                foreach ($this->mobilier->salleDangereuseAdjacentes($quete->carte, (int) $etat->position_x, (int) $etat->position_y) as $meuble) {
                    if (! $meuble['params']['desamorcable']) {
                        continue; // la forge des nains : aucun désamorçage dans son texte
                    }

                    $x = (int) $meuble['entree']['x'];
                    $y = (int) $meuble['entree']['y'];

                    $options[] = [
                        'id' => "desamorcer_{$x}_{$y}",
                        'libelle' => $sansOutils
                            ? "Désamorcer {$meuble['nom']} — 1 dé de combat (seul le bouclier noir rate)"
                            : "Désamorcer {$meuble['nom']} — jet de Body",
                        'type' => 'desamorcage',
                        ...($sansOutils ? [] : ['jet' => ['attribut' => 'body', 'difficulte' => ResolveurTour::DIFFICULTE_DESAMORCAGE]]),
                        'parametres' => ['mobilier' => ['x' => $x, 'y' => $y]],
                    ];
                }
            }

            // COFFRE PIÉGÉ de l'auteur (mode classique, lot E1) : trouvé par la fouille des pièges de la salle, il se
            // désamorce comme un piège — même verbe, même jet (`ResolveurTour::jetDesamorcage()`), depuis la salle du coffre.
            // Le résolveur revalide tout (`Classique\CoffresPieges::aDesamorcer()`).
            if ($etat !== null && $etat->position_x !== null && $quete->carte !== null && $quete->estConstruite()
                && $this->pieges->peutDesamorcer($personnage)) {
                $salleIci = \App\Partie\Salles::indexDe((array) ($quete->carte->grille['salles'] ?? []), (int) $etat->position_x, (int) $etat->position_y);
                $coffres = app(\App\Partie\Classique\CoffresPieges::class);
                $coffre = $salleIci === null ? null : $coffres->aDesamorcer($quete, $salleIci);

                if ($coffre !== null) {
                    $sansOutils = in_array($personnage->classe, MoteurPieges::SANS_OUTILS, true);
                    $options[] = [
                        'id' => 'desamorcer_coffre',
                        'libelle' => 'Désamorcer le coffre ('.$coffres->nom($coffre).')'
                            .($sansOutils ? ' — 1 dé de combat (seul le bouclier noir rate)' : ' — jet de Body'),
                        'type' => 'desamorcage',
                        ...($sansOutils ? [] : ['jet' => ['attribut' => 'body', 'difficulte' => ResolveurTour::DIFFICULTE_DESAMORCAGE]]),
                        'parametres' => ['coffre' => $salleIci],
                    ];
                }
            }

            // Équiper / ranger une pièce en pleine quête (doc 01 §149) = action
            // du tour. Depuis 2026-09-18 (René, doc contrat-api « Équiper,
            // ranger et attaquer passent au sous-choix ») CHAQUE geste est
            // UNE SEULE option portant `parametres.pieces[]`, au patron du
            // 2026-09-01 : « l'option ne doit pas ÊTRE la pièce, elle doit
            // PORTER la liste des pièces ». Mesure qui a motivé la
            // conversion : dix options d'équipement pour UNE SEULE pièce au
            // sac de Grom (une par pièce ET par main).
            //
            // Réutilise l'inventaire réel (`$lignesInventaire`, chargée avant
            // ce bloc pour servir aussi à « jeter », gratuit et hors de cette
            // garde) : « Équiper » les pièces d'équipement du sac, « Ranger »
            // celles portées.
            $portees = $lignesInventaire
                ->filter(fn ($l) => in_array($l->emplacement, Equipement::SLOTS, true))
                ->keyBy('emplacement')
                ->all();

            $piecesAEquiper = [];
            $piecesARanger = [];

            foreach ($lignesInventaire as $ligne) {
                $objet = $ligne->objet;
                if ($objet === null || ! in_array($objet->emplacement, Equipement::SLOTS, true)) {
                    continue;
                }

                if ($ligne->emplacement === 'sac') {
                    // ⚠ `Equipement::detailEquipabilite()` reste le point de
                    // passage unique avec le sac du hub (`/moi`) : il écarte
                    // les slots où monter la pièce ne changerait RIEN (deux
                    // exemplaires identiques — René, 2026-09-04) et nomme ce
                    // que chaque slot restant remplace. L'ENTRÉE, pas
                    // l'option, porte désormais ce filtre.
                    $detail = $this->equipement->detailEquipabilite($objet, $ligne, $portees);

                    if ($detail['slots_utiles'] === []) {
                        continue; // équiper ne changerait rien : pas d'entrée
                    }

                    $piecesAEquiper[] = [
                        'cle' => "piece:{$ligne->id}",
                        'inventaire_id' => (int) $ligne->id,
                        'nom' => $objet->nom,
                        // Une arme à UNE main garde DEUX slots utiles : c'est
                        // ce qui ouvre le troisième niveau côté manette (le
                        // choix de main), exactement comme une entrée qui
                        // porte des `cibles`.
                        'slots' => $detail['slots_utiles'],
                        'remplace' => $detail['remplace'],
                    ];
                } elseif (in_array($ligne->emplacement, Equipement::SLOTS, true) && $this->equipement->retirable($ligne)) {
                    // Une pièce INAMOVIBLE (malédiction portée) ne se range pas : `desequiper()` la refuserait.
                    $piecesARanger[] = [
                        'cle' => "piece:{$ligne->id}",
                        'inventaire_id' => (int) $ligne->id,
                        'nom' => $objet->nom,
                    ];
                }
            }

            if ($piecesAEquiper !== []) {
                $options[] = [
                    'id' => 'equiper',
                    'libelle' => 'Équiper',
                    'type' => 'equiper',
                    'parametres' => ['pieces' => $piecesAEquiper],
                ];
            }

            if ($piecesARanger !== []) {
                $options[] = [
                    'id' => 'ranger',
                    'libelle' => 'Ranger',
                    'type' => 'desequiper',
                    'parametres' => ['pieces' => $piecesARanger],
                ];
            }

            // ÉCHANGER — désormais la SÉANCE du canon (révision René
            // 2026-09-17), bidirectionnelle et multiple pour UNE action : doc
            // 01 §7 dit « transférer armes/armures ENTRE LES DEUX inventaires,
            // dans la limite des capacités RESPECTIVES ». La première
            // livraison appelait `DonObjet::donner()` un objet à la fois,
            // cible par cible — la forme du don au hub, pas celle de la
            // règle : deux sacs PLEINS qui échangent deux armures est légal
            // au canon, et pourtant AUCUN ordre d'application ne passerait un
            // contrôle pièce par pièce (le premier mouvement échoue toujours,
            // quel que soit le sens). `SeanceEchange::resoudre()` juge donc
            // le NET des deux sacs une seule fois côté résolveur ; le menu ne
            // fait plus que présenter les deux sacs côte à côte, PAR ALLIÉ
            // (`parametres.allies[]`, `cle: "heros:{id}"`) — le patron
            // d'adjacence reste celui de `relever` ci-dessus, Manhattan = 1.
            //
            // ⚠ `encombrant` est publié PAR PIÈCE (même filtre que
            // `CapaciteSac::occupation()` : seul l'emplacement `sac` compte,
            // un consommable jamais) pour que la manette affiche un total qui
            // bouge en direct SANS re-dériver cette règle — elle additionne
            // des entiers, elle ne juge jamais elle-même ce qui est
            // encombrant. La validation à la soumission reste entièrement
            // côté serveur (`SeanceEchange`) : cet aperçu peut se tromper.
            $voisins = $quete->etatsPersonnages()
                ->where('tombe', false)
                ->where('personnage_id', '!=', $personnage->id)
                ->with('personnage')
                ->get()
                ->filter(fn ($e) => $e->personnage !== null && $e->position_x !== null
                    && ! MaledictionLoupGarou::estEnLoup($e->personnage)
                    && Grille::sontAdjacentes(
                        (int) $e->position_x, (int) $e->position_y,
                        (int) $etat->position_x, (int) $etat->position_y,
                        carte: $quete->carte,
                    ));

            if ($voisins->isNotEmpty()) {
                $sacPublie = fn ($lignes) => $lignes->map(fn ($l) => [
                    'inventaire_id' => (int) $l->id,
                    'nom' => $l->objet->nom,
                    'quantite' => (int) $l->quantite,
                    'encombrant' => $l->emplacement === 'sac',
                ])->values()->all();

                $monSac = $sacPublie($lignesJetables);
                $maCapacite = [
                    'occupation' => CapaciteSac::occupation($personnage),
                    'max' => CapaciteSac::pour($personnage),
                ];

                $entreesEchange = $voisins->map(function ($e) use ($sacPublie, $monSac, $maCapacite) {
                    $sonSacLignes = $e->personnage->inventaire()->with('objet')->orderBy('id')->get()
                        ->filter(fn ($l) => $l->objet !== null && ! in_array($l->emplacement, Equipement::SLOTS, true));

                    return [
                        'cle' => "heros:{$e->personnage_id}",
                        'nom' => $e->personnage->nom,
                        'mon_sac' => $monSac,
                        'son_sac' => $sacPublie($sonSacLignes),
                        'ma_capacite' => $maCapacite,
                        'sa_capacite' => [
                            'occupation' => CapaciteSac::occupation($e->personnage),
                            'max' => CapaciteSac::pour($e->personnage),
                        ],
                    ];
                })->values()->all();

                $options[] = [
                    'id' => 'echanger',
                    'libelle' => 'Échanger avec un allié adjacent',
                    'type' => 'echanger',
                    'parametres' => ['allies' => $entreesEchange],
                ];
            }
        }

        // Sorts / parchemins / concentration = créneau ACTION. Réserve arcanique
        // (nœud magicien) : un SECOND sort reste proposé même après avoir déjà
        // agi ce tour, tant que ce bonus n'a pas encore été consommé.
        // …ou par la Baguette de Rappel, qui accorde le même second sort sans
        // coûter de point de compétence. Le menu doit connaître les DEUX
        // sources : le résolveur accepte l'objet, mais le contrôleur refuse
        // toute option absente du dernier menu — c'est exactement le trou par
        // lequel la seconde attaque de la Potion d'héroïsme était devenue
        // injouable.
        // …ou par la Potion of Magical Aptitude (Wizards of Morcar, doc 18) :
        // « cast 2 known spells instead of 1 during this turn » — TROISIÈME
        // source du MÊME bonus (`etat.bonus_sort_utilise`), buff de potion lu
        // par `MoteurSorts::aBuff()` plutôt qu'un talent ou une charge
        // d'objet. Les trois ne se cumulent pas : un magicien équipé qui boit
        // la potion n'obtient pas un troisième sort.
        $bonusReserveArcaniqueDisponible = $etat !== null && $aAgi
            && ! (bool) ($etat->bonus_sort_utilise ?? false)
            && ($this->talents->a($personnage, 'sort_supplementaire_par_tour')
                || $this->charges->pieceActive($personnage, 'second_sort_par_tour') !== null
                || $this->sorts->aBuff($personnage, MotsClesEquipement::SECOND_SORT_PAR_TOUR));

        // GRÉSIL AVEUGLANT : « may not […] cast spells » — rien de ce qui lance un
        // sort n'est offert (le résolveur refuse au même prédicat).
        $sortsInterdits = $this->sorts->sortsInterdits($personnage);

        if ($etat !== null && ! $aAgi && ! $actionInterdite) {
            foreach ($this->sorts->options($groupe, $quete, $personnage) as $option) {
                if ($sortsInterdits && self::estLancerDeSort($option)) {
                    continue;
                }

                $options[] = $option;
            }

            // TUNNELIER (nain·Mine, lot B) : l'effet du sort, pour ce tour. Un sort d'action : même bloc.
            foreach ($this->sorts->optionTunnelier($personnage, $etat) as $option) {
                $options[] = $option;
            }

            // SORTS DE DREAD DU PORTEUR (Talisman du Savoir maudit, 2026-10-29) : le porteur lance un sort du maître du
            // donjon sur les monstres. Un sort d'action comme les autres : Grésil l'interdit comme tout lancer
            // (`sortsInterdits`), et `SortsDreadPorteur::entrees()` ne rend que ce que le résolveur acceptera.
            $sortsDreadPorteur = app(SortsDreadPorteur::class)->entrees($quete, $etat, $personnage);

            if ($sortsDreadPorteur !== [] && ! $sortsInterdits) {
                $options[] = [
                    'id' => 'lancer_sort_dread',
                    'libelle' => 'Lancer un sort de Dread',
                    'type' => 'lancer_sort_dread',
                    'parametres' => ['sorts' => $sortsDreadPorteur],
                ];
            }
        } elseif ($bonusReserveArcaniqueDisponible && ! $sortsInterdits) {
            // Bonus déjà consommé le créneau action normal : seul un second
            // SORT connu (pas un parchemin/la concentration) reste proposable.
            foreach ($this->sorts->options($groupe, $quete, $personnage) as $option) {
                if (($option['type'] ?? null) === 'sort') {
                    $options[] = $option;
                }
            }
        }

        // MÉMOIRE PARFAITE (magicien, lot B) : un geste libre, hors du bloc `! $aAgi` — comme les objets, il ne
        // dépend pas du créneau d'action. Le même garde-fou que « Se concentrer » : pas de geste de sort sous Grésil.
        if ($etat !== null && ! $sortsInterdits && ! $actionInterdite) {
            foreach ($this->sorts->optionsGesteLibre($personnage, $etat) as $option) {
                $options[] = $option;
            }
        }

        // OBJETS — option UNIQUE « Utiliser un objet », HORS du bloc `! $aAgi`
        // ci-dessus (corrigé 2026-09-01). Les consommables gratuits en
        // héritaient et disparaissaient dès que le héros avait agi, ce qui
        // contredisait leur gratuité même : une potion se boit après avoir
        // frappé. La liste, elle, sait se restreindre au gratuit dans ce cas.
        if ($etat !== null && ! $actionInterdite
            && $etat->position_x !== null && $quete->carte !== null) {
            foreach ($this->objetsDeMateriel(
                $quete, $personnage, $etat,
                (int) $etat->position_x, (int) $etat->position_y, $aAgi,
            ) as $option) {
                $options[] = $option;
            }
        }

        // ⚠ PAS de garde `action_interdite` sur ce bloc entier : ouvrir une
        // porte et actionner un levier restent permis à l'ÉVANESCENT — « il ne
        // peut que bouger et ouvrir des portes », c'est le texte de la carte et
        // tout l'intérêt du sort. Seules les FOUILLES sont gardées, plus bas.
        if ($etat !== null && $etat->position_x !== null && $quete->carte !== null) {
            $px = (int) $etat->position_x;
            $py = (int) $etat->position_y;

            // ⚠ OUVRIR UNE PORTE EST HORS DU VERROU `! $aAgi`, et ce n'est pas
            // un détail : c'est une INTERACTION LIBRE (E2) qui ne consomme aucun
            // créneau — `ResolveurTour::creneauOption()` la range dans
            // `interaction`, et son propre commentaire promettait déjà « on peut
            // reprendre son déplacement juste après ».
            //
            // ⚠ Elle était pourtant enfermée dans le même `if (! $aAgi)` que les
            // fouilles et les jets, si bien qu'un héros qui ATTAQUAIT D'ABORD ne
            // voyait plus la porte devant lui — le moteur l'aurait acceptée, le
            // menu ne la proposait plus, et la manette refuse ce qui n'est pas
            // dans le dernier menu. Signalé en partie réelle le 2026-09-04.
            // C'est exactement le défaut de la Potion d'héroïsme, dont le second
            // coup dormait derrière le même verrou : un bloc entier gardé sur un
            // créneau que la moitié de son contenu ne consomme pas.
            //
            // UNE OPTION PAR PORTE close adjacente (2026-10-17) : un héros dans un
            // coin en touche deux, et chacune s'ouvre POUR ELLE-MÊME — une seule
            // offerte, l'autre annoncée « à portée » et refusée (422). Simplement
            // fermée → ouverture libre (E2) ; verrouillée à clé → seulement avec la
            // clé. La liste est `MoteurPortes::portesFermeesAdjacentes()`, lue aussi
            // par le résolveur : ce que le menu offre, le résolveur l'accepte, et rien
            // d'autre.
            // Les portes offertes CE TOUR, tous gestes confondus : leur nombre décide du suffixe
            // de DIRECTION des libellés (2026-10-17). Une seule porte garde son libellé d'origine.
            // Les portes de pierre entrent dans ce compte, avec la même garde que leur bloc plus
            // bas (`! $aAgi` et les dés de base) : UN calcul, lu des deux côtés.
            $closes = $this->portes->portesFermeesAdjacentes($quete->carte, $px, $py);
            // PORTES À TÉLÉPORTATION (*Castle of Mystery*) : une seule par tour — passée, plus aucune porte n'est offerte
            // (`Quete::porteTeleportationJouee()`, le prédicat que le résolveur relit).
            if ($quete->portesTeleportent() && $etat !== null && $quete->porteTeleportationJouee($etat)) {
                $closes = [];
            }
            // PORTE QU'ON FRAPPE (mode classique, lot E2, F6646 q. 3) : « the door is locked, and they instead knock on it (no
            // action required) » — geste libre, offert sur chaque porte à frapper au contact (liste relue par le résolveur).
            foreach ($this->portes->portesAFrapperAdjacentes($quete->carte, $px, $py) as $aFrapper) {
                $p = $aFrapper['porte'];
                $cote = (string) ($p['cote'] ?? 'e');
                $options[] = [
                    'id' => "frapper_porte_{$p['x']}_{$p['y']}_{$cote}",
                    'libelle' => 'Frapper à la porte'.$this->suffixeDirectionPorte($quete, $p, $px, $py, true),
                    'type' => 'frapper_porte',
                    'parametres' => ['porte' => ['x' => (int) $p['x'], 'y' => (int) $p['y'], 'cote' => $cote]],
                ];
            }
            $pierres = (! $aAgi && (int) $personnage->des_attaque >= MoteurPortes::DES_MINIMUM_PORTE_PIERRE)
                ? $this->portes->portesDePierreAdjacentes($quete->carte, $px, $py)
                : [];
            // Les verrous qu'une CLÉ ouvre : la porte à clé ET la grille de fer (`MoteurPortes::VERROUS_A_CLE`, une liste).
            $cleDuHeros = fn (array $p): bool => in_array($p['verrou']['type'] ?? null, MoteurPortes::VERROUS_A_CLE, true)
                && $this->portes->possedeCle($personnage, $p['verrou']);
            $ouvrables = array_filter(
                $closes,
                fn (array $c) => $this->portes->ouvrableAMain($c['porte']) || $cleDuHeros($c['porte']),
            );
            // SOURIS FAMILIÈRE (chantier EXT-CRYPTE, 2026-10-23) : une ligne d'inventaire, lue par le SEUL point de
            // passage `Equipement::ligneSouris()` — celui que le résolveur relit pour la consommer.
            $ligneSouris = $this->equipement->ligneSouris($personnage);
            // PORTE À CONDITION (Kellar's Keep, 2026-10-23) : offerte à tout héros au contact (le jet n'échoue pas « d'avance » :
            // un échec ferme seulement le tour). Lue par le menu ET par `resoudreForcerPorteCondition()`.
            $conditions = $this->portes->portesConditionAdjacentes($quete->carte, $px, $py);
            // GRILLE DE FER (Mage of the Mirror, 2026-10-29) : compte dans les portes offertes, pour que le libellé nomme la direction.
            $grilles = $this->portes->portesGrilleAdjacentes($quete->carte, $px, $py);
            $offertes = array_unique(array_merge(
                array_column($conditions, 'index'),
                array_column($grilles, 'index'),
                array_column($ouvrables, 'index'),
                (bool) $personnage->benediction_oracle ? array_column($closes, 'index') : [],
                $ligneSouris !== null ? array_column($closes, 'index') : [],
                array_column($pierres, 'index'),
            ));
            $plusieurs = count($offertes) > 1;

            foreach ($closes as $porte) {
                $p = $porte['porte'];
                $cote = (string) ($p['cote'] ?? 'e');
                $avecCle = $cleDuHeros($p);
                $suffixe = $this->suffixeDirectionPorte($quete, $p, $px, $py, $plusieurs);

                if ($this->portes->ouvrableAMain($p) || $avecCle) {
                    // Même option, le nom de ce qu'on ouvre : un MIROIR (passage secret habillé, Mage of the Mirror) ou une
                    // GRILLE DE FER (lot F des restes), 2026-10-29.
                    $objet = match (true) {
                        ($p['habillage'] ?? null) === MoteurPortes::HABILLAGE_MIROIR => 'le miroir',
                        ($p['verrou']['type'] ?? null) === MoteurPortes::VERROU_GRILLE => 'la grille de fer',
                        default => 'la porte',
                    };

                    $options[] = [
                        'id' => "ouvrir_porte_{$p['x']}_{$p['y']}_{$cote}",
                        'libelle' => "Ouvrir {$objet}".$suffixe.($avecCle ? ' (clé)' : ''),
                        'type' => 'ouvrir_porte',
                        'parametres' => ['porte' => ['x' => (int) $p['x'], 'y' => (int) $p['y'], 'cote' => $cote]],
                    ];
                }

                // BÉNÉDICTION DE L'ORACLE, option (a) (First Light, FL-Q p. 6) :
                // « ask Zargon to reveal a room behind a closed adjacent door »
                // — SANS l'ouvrir, qu'elle soit simplement close OU verrouillée
                // (c'est tout l'intérêt : regarder sans la clé). NOTRE
                // arbitrage, écrit comme tel : une INTERACTION LIBRE comme
                // `ouvrir_porte` elle-même — la carte ne dit pas que demander à
                // l'Oracle coûte l'action, et une ressource déjà rare (gagnée
                // une fois par épreuve réussie) n'a pas à concurrencer le
                // combat pour exister.
                if ((bool) $personnage->benediction_oracle) {
                    $options[] = [
                        'id' => "oracle_salle_{$p['x']}_{$p['y']}_{$cote}",
                        'libelle' => "Bénédiction de l'Oracle — révéler la salle{$suffixe}",
                        'type' => 'oracle_salle',
                        'parametres' => ['porte' => ['x' => (int) $p['x'], 'y' => (int) $p['y'], 'cote' => $cote]],
                    ];
                }

                // SOURIS FAMILIÈRE (The Crypt of Perpetual Darkness, quête 2 note B) : le geste de la Bénédiction de
                // l'Oracle — regarder la salle derrière une porte close SANS l'ouvrir — payé d'une CHARGE de la souris.
                // Offerte sur chaque porte close adjacente tant qu'une souris reste utilisable. Le résolveur refuse ce
                // que le menu n'offre pas, et le menu n'offre pas ce que le résolveur refuserait (même ligne).
                if ($ligneSouris !== null) {
                    $options[] = [
                        'id' => "lacher_souris_{$p['x']}_{$p['y']}_{$cote}",
                        'libelle' => 'Lâcher la souris devant la porte'.$suffixe,
                        'type' => 'lacher_souris',
                        'parametres' => ['porte' => ['x' => (int) $p['x'], 'y' => (int) $p['y'], 'cote' => $cote]],
                    ];
                }
            }
        }

        // PLANQUE (mode classique, lot E2, F6646 p. 7) : le dé rouge du soin attend sa répartition — « the hero decides the
        // distribution between the two pools ». Geste libre (la répartition fait partie de l'action déjà prise) ; la liste
        // est celle de `Planque::repartitions()`, que le résolveur revalide.
        if ($etat !== null && ($jetPlanque = app(\App\Partie\Classique\Planque::class)->jetEnAttente($quete, $personnage)) !== null) {
            foreach (app(\App\Partie\Classique\Planque::class)->repartitions($personnage, $jetPlanque) as $r) {
                $options[] = [
                    'id' => "repartir_planque_{$r['corps']}",
                    'libelle' => "Planque ({$jetPlanque} au dé) : {$r['corps']} au Corps, {$r['esprit']} à l'Esprit",
                    'type' => 'repartir_planque',
                    'parametres' => ['corps' => $r['corps'], 'esprit' => $r['esprit']],
                ];
            }
        }

        // MARCHÉ SOUTERRAIN EN QUÊTE (mode classique, lot E2, F6646 p. 2, q. 2 G) : dans la salle de Zerese, chaque héros
        // achète et vend pour lui, gestes libres. Étal fermé : une option pour l'ouvrir ; ouvert : un achat par article
        // payable et rangeable, une vente par ligne revendable, et de quoi le refermer — listes relues par le résolveur.
        $souterrain = app(\App\Partie\Classique\MarcheSouterrain::class);
        if (! $aJoue && $souterrain->present($quete, $etat)) {
            if (! $souterrain->ouvert($etat)) {
                $options[] = ['id' => 'ouvrir_etal', 'libelle' => 'Marché souterrain — voir l\'étal', 'type' => 'ouvrir_etal'];
            } else {
                foreach ($souterrain->achats($groupe, $personnage) as $a) {
                    $options[] = ['id' => "acheter_etal_{$a['objet_id']}", 'libelle' => "Acheter : {$a['nom']} — {$a['prix']} po",
                        'type' => 'acheter_etal', 'parametres' => ['objet_id' => $a['objet_id'], 'prix' => $a['prix']]];
                }
                foreach ($souterrain->ventes($groupe, $personnage) as $v) {
                    $options[] = ['id' => "vendre_etal_{$v['inventaire_id']}", 'libelle' => "Vendre : {$v['nom']} — {$v['prix']} po",
                        'type' => 'vendre_etal', 'parametres' => ['inventaire_id' => $v['inventaire_id'], 'prix' => $v['prix']]];
                }
                $options[] = ['id' => 'fermer_etal', 'libelle' => 'Quitter l\'étal', 'type' => 'fermer_etal'];
            }
        }

        // LIBÉRER UN CAPTIF (mission « secourir », 2026-10-04, chantier 3b) : un héros
        // au contact d'un captif NON ENCORE libéré peut le libérer — il devient un allié
        // contrôlé par CE héros pour le reste de la quête (chantier 3a,
        // `ResolveurTour::resoudreLibererCaptif()`).
        //
        // GRATUIT depuis le 2026-10-15 (René : aucun livret n'impose de coût — Frozen
        // Horror p. 19, Mage of the Mirror p. 4) : `creneauOption('liberer_captif')` rend
        // `interaction`, ni le déplacement ni l'action. ⚠ Donc HORS du verrou `! $aAgi`,
        // exactement comme `ouvrir_porte` juste au-dessus : un héros qui a déjà frappé
        // peut encore libérer son captif, et le menu doit le dire — le résolveur
        // l'accepte, une option absente serait la même faille que la porte du 2026-09-04.
        // Gardé par `! $actionInterdite` : l'Évanescent « ne peut que bouger et ouvrir des
        // portes » (même garde que la plupart des gestes ci-dessous).
        if (! $actionInterdite && $etat !== null && $etat->position_x !== null) {
            $captifs = GroupeMercenaire::where('groupe_id', $groupe->id)
                ->where('etat', 'captif')
                ->whereNotNull('position_x')
                ->with('mercenaire')
                ->get()
                ->filter(fn (GroupeMercenaire $c) => Grille::sontAdjacentes(
                    (int) $c->position_x, (int) $c->position_y,
                    (int) $etat->position_x, (int) $etat->position_y,
                    carte: $quete->carte,
                ));

            foreach ($captifs as $captif) {
                $options[] = [
                    'id' => "liberer_{$captif->id}",
                    'libelle' => "Libérer {$captif->mercenaire?->nom}",
                    'type' => 'liberer_captif',
                    'parametres' => ['allie_id' => (int) $captif->id],
                ];
            }
        }

        // Tout ce qui suit COÛTE l'action — fouilles, leviers (depuis le
        // 2026-08-24), destruction de mobilier, poussée, épreuves — et reste
        // donc bien derrière `! $aAgi`.
        if (! $aAgi && $etat !== null) {
            // RÉCEPTACLE (lot E2, F9528 q. 8) : jeter l'objet qu'une note attend dans la Fosse — une action.
            if (! $actionInterdite) {
                foreach (app(\App\Partie\Classique\ReceptacleObjets::class)->jetables($quete, $personnage, $etat) as $jet) {
                    $options[] = [
                        'id' => "jeter_objet_quete_{$jet['ligne']->id}",
                        'libelle' => "Jeter {$jet['ligne']->objet->nom} dans la fosse",
                        'type' => 'jeter_objet_quete',
                        'parametres' => ['inventaire_id' => (int) $jet['ligne']->id],
                    ];
                }
            }
            // LE CAPTIF CACHÉ (lot E2, Spirit Queen q. 5) : « use an action to search for Udren in any room where an Orc is
            // present […] may be done during combat » (`Classique\Escorte::rechercheOfferte()`, que le résolveur relit).
            if (! $actionInterdite && app(\App\Partie\Classique\Escorte::class)->rechercheOfferte($quete, $etat)) {
                $options[] = [
                    'id' => 'chercher_captif',
                    'libelle' => 'Chercher '.($quete->captif?->mercenaire?->nom ?? 'le captif').' dans cette salle',
                    'type' => 'recherche_captif',
                ];
            }
            // LE RAPPEL DE LA REINE (lot E2, Spirit Queen q. 14 C) : une action, contre une figure `rappelable` en vue.
            if (! $actionInterdite) {
                foreach (app(\App\Partie\Classique\RappelDeLaReine::class)->cibles($quete, $etat) as $figure) {
                    $options[] = [
                        'id' => 'rappeler_'.$figure->id,
                        'libelle' => 'Rappeler à '.$figure->nomAffiche().' son passé — un dé de combat, un bouclier la touche',
                        'type' => 'rappel_figure',
                        'parametres' => ['cible_id' => (int) $figure->id],
                    ];
                }
            }
            // GESTES DE QUÊTE (lot E2, Spirit Queen q. 7 D, 8 B) : l'action que l'auteur offre dans la salle — un par choix
            // (`Classique\GestesDeQuete::disponibles()`, que le résolveur relit).
            if (! $actionInterdite) {
                foreach (app(\App\Partie\Classique\GestesDeQuete::class)->disponibles($quete, $personnage, $etat) as $geste) {
                    $options[] = [
                        'id' => 'geste_'.$geste['geste'].($geste['choix'] === null ? '' : '_'.$geste['choix']),
                        'libelle' => $geste['libelle'],
                        'type' => 'geste_de_quete',
                        'parametres' => ['geste' => $geste['geste'], 'choix' => $geste['choix']],
                    ];
                }
            }
            // PLANQUE (lot E2) : « As an action once per quest while in the hideout, each hero may roll one red die ».
            if (! $actionInterdite && app(\App\Partie\Classique\Planque::class)->soinDisponible($quete, $personnage, $etat)) {
                $options[] = [
                    'id' => 'soin_planque',
                    'libelle' => 'Se soigner à la planque — un dé rouge, à répartir entre le Corps et l\'Esprit',
                    'type' => 'soin_planque',
                ];
            }

            if ($etat->position_x !== null && $quete->carte !== null) {
                $px = (int) $etat->position_x;
                $py = (int) $etat->position_y;

                // Mobilier fouillable au contact (doc 17) : un coffre, un
                // tombeau, une armoire s'ouvrent — ce n'est pas du décor. Une
                // seule fois pour le groupe : c'est un objet, pas une table de
                // trésor. Créneau ACTION, comme la fouille de salle.
                // ⚠ MODE CLASSIQUE (partie d'essai du lot E4, 2026-11-29) : le livret n'a pas de fouille de MEUBLE — on fouille le
                // trésor de la SALLE, et une note dit ce que le coffre contient. La fouille de meuble du RPG y ajoutait de l'or que le
                // livret ne donne pas, et contournait le piège d'un coffre (`coffres_pieges`, posé sur la fouille de la salle).
                foreach (($actionInterdite || $quete->estConstruite() ? [] : $this->mobilier->fouillablesAdjacents($quete->carte, $px, $py, (int) $personnage->id)) as $meuble) {
                    $options[] = [
                        'id' => "fouiller_mobilier_{$meuble['index']}",
                        'libelle' => "Fouiller : {$meuble['nom']}",
                        'type' => 'fouille_mobilier',
                        'parametres' => ['index' => $meuble['index'], 'nom' => $meuble['nom']],
                    ];
                }

                // LEVIER — jet de BODY depuis le 2026-08-24 (décision de René),
                // et non plus une interaction gratuite.
                //
                // ⚠ C'est le principal emploi de `attribut_body` : un levier est
                // toujours là, quand un piège détecté au contact et une fosse
                // sur le trajet sont des accidents. Trois nœuds de la grille
                // (*Colosse*, *Ancré*, *Corps aguerri*) n'avaient jusqu'ici
                // presque rien à faire tourner.
                //
                // ⚠ RETENTABLE sans limite, contrairement aux épreuves : c'est
                // exactement ce qui autorise une salle à ne tenir qu'à ce levier
                // sans jamais se sceller. Le prix est l'action dépensée, tour
                // après tour.
                foreach ($this->portes->leviersAdjacents($quete->carte, $px, $py) as $levier) {
                    // Un levier DÉJÀ FORCÉ (sa porte est ouverte) reste sur la carte,
                    // mais n'est plus une action : le menu ne l'offre pas, et le
                    // résolveur refuse le geste (`MoteurPortes::levierAOuvrir()`).
                    if (! $levier['actionnable']) {
                        continue;
                    }

                    $difficulte = DifficulteBody::plafonnee($quete, (int) ($levier['difficulte'] ?? 2));

                    // ⚠ Le TYPE d'option reste `actionner_levier` : un jet de
                    // Body n'a ni contexte ni relance à gagner de `resoudreJet`,
                    // et le basculer en `jet` aurait cassé la narration
                    // (`ChoixController` mappe ce type sur le temps fort
                    // `levier_actionne`), l'icône de la manette et les tests. Le
                    // jet est décrit ici pour le libellé, et lancé par
                    // `resoudreActionnerLevier()`.
                    $options[] = [
                        'id' => "actionner_levier_{$levier['x']}_{$levier['y']}",
                        'libelle' => "Forcer le levier — jet de Body (difficulté {$difficulte})",
                        'type' => 'actionner_levier',
                        'jet' => ['attribut' => 'body', 'difficulte' => $difficulte],
                        'parametres' => ['levier' => ['x' => $levier['x'], 'y' => $levier['y'], 'levier_id' => $levier['levier_id']]],
                    ];
                }

                // PORTE DE PIERRE (Against the Ogre Horde p. 4) : « a hero
                // rolls their base Attack dice. If the roll includes two
                // skulls, the door swings open. […] the wizard rolls 1
                // Attack die, and therefore cannot open a stone doorway. »
                // ⚠ « base » = `personnage->des_attaque`, la valeur à MAINS
                // NUES de la classe (`ClasseHerosSeeder`), JAMAIS l'arme — la
                // même colonne que `resoudreDetacherRejetons()` emploie déjà
                // pour un jet hors combat. Le menu n'offre l'option QU'à qui
                // lance au moins `MoteurPortes::DES_MINIMUM_PORTE_PIERRE` dés
                // (« le menu n'offre pas ce que le résolveur refuse ») : un
                // magicien seul devant cette porte ne voit RIEN à faire ici
                // — elle reste visible sur la carte, juste hors de sa portée.
                // Une option PAR porte de pierre adjacente, comme `ouvrir_porte` (2026-10-17).
                $desBase = (int) $personnage->des_attaque;

                if ($desBase >= MoteurPortes::DES_MINIMUM_PORTE_PIERRE) {
                    foreach ($pierres as $portePierre) {
                        $p = $portePierre['porte'];
                        $cote = (string) ($p['cote'] ?? 'e');
                        $suffixe = $this->suffixeDirectionPorte($quete, $p, $px, $py, $plusieurs);
                        $options[] = [
                            'id' => "forcer_porte_pierre_{$p['x']}_{$p['y']}_{$cote}",
                            'libelle' => "Pousser la porte de pierre{$suffixe} — {$desBase} dés d'attaque (2 crânes requis)",
                            'type' => 'forcer_porte_pierre',
                            'parametres' => ['porte' => ['x' => (int) $p['x'], 'y' => (int) $p['y'], 'cote' => $cote]],
                        ];
                    }
                }

                // PORTE À CONDITION (Kellar's Keep, F4543 p. 19 note A, p. 25 note D) : deux dés rouges contre la valeur du verrou,
                // le libellé DÉCIDÉ ici avec les chiffres du héros (`MoteurPortes::libelleCondition()`). Une option PAR porte,
                // comme `ouvrir_porte`, et le résolveur revalide la même question (adjacence, porte fermée, verrou).
                foreach ($conditions as $porteCondition) {
                    $p = $porteCondition['porte'];
                    $cote = (string) ($p['cote'] ?? 'e');
                    $verrou = (array) $p['verrou'];
                    $suffixe = $this->suffixeDirectionPorte($quete, $p, $px, $py, $plusieurs);
                    $options[] = [
                        'id' => "forcer_porte_condition_{$p['x']}_{$p['y']}_{$cote}",
                        'libelle' => 'Forcer la '.$verrou['libelle'].$suffixe.' — '.MoteurPortes::libelleCondition($verrou, $personnage),
                        'type' => 'forcer_porte_condition',
                        'parametres' => ['porte' => ['x' => (int) $p['x'], 'y' => (int) $p['y'], 'cote' => $cote]],
                    ];
                }

                // GRILLE DE FER (Mage of the Mirror, F7539 quête 10 note G ; décision F1 du plan restes, 2026-10-29) : la voie FORCE,
                // deux dés rouges sous le Corps de départ — le test de la porte à condition (`MoteurPortes::FORCE_GRILLE`), une option
                // PAR grille adjacente. La voie CLÉ n'a pas d'option ici : c'est `ouvrir_porte` « (clé) », offert plus haut quand le
                // héros porte la clé. Une grille fermée ne s'ouvre pas à la main : le menu n'offre que ce que le résolveur accepte.
                foreach ($grilles as $grille) {
                    $p = $grille['porte'];
                    $cote = (string) ($p['cote'] ?? 'e');
                    $verrou = (array) $p['verrou'];
                    $suffixe = $this->suffixeDirectionPorte($quete, $p, $px, $py, $plusieurs);
                    $options[] = [
                        'id' => "forcer_grille_{$p['x']}_{$p['y']}_{$cote}",
                        'libelle' => 'Forcer la '.$verrou['libelle'].$suffixe.' — '.MoteurPortes::libelleCondition($verrou, $personnage),
                        'type' => 'forcer_grille',
                        'parametres' => ['porte' => ['x' => (int) $p['x'], 'y' => (int) $p['y'], 'cote' => $cote]],
                    ];
                }

                // MOBILIER DESTRUCTIBLE — l'obstacle qu'on fracasse (2026-08-24).
                // ⚠ Une pièce FOUILLABLE détruite rend une dernière fouille à son
                // destructeur : c'est le troc, on ouvre le passage et on rafle le
                // fond, mais plus personne ne la fouillera.
                foreach ($this->mobilier->destructiblesAdjacents($quete->carte, $px, $py, (int) $personnage->id) as $meuble) {
                    $difficulte = DifficulteBody::plafonnee($quete, (int) $meuble['type']->difficulte_destruction);

                    $options[] = [
                        'id' => "detruire_mobilier_{$meuble['index']}",
                        'libelle' => "Fracasser : {$meuble['nom']} — jet de Body (difficulté {$difficulte})",
                        'type' => 'jet',
                        'jet' => ['attribut' => 'body', 'difficulte' => $difficulte],
                        'parametres' => ['mobilier' => $meuble['index'], 'nom' => $meuble['nom']],
                    ];
                }

                // MOBILIER ATTAQUABLE — la TROISIÈME voie, au COMBAT (2026-10-04).
                // Crystal Cluster (Delthrak, 6 PV, « cannot defend »), Haut Autel
                // et Coffres du Dread (Morcar, « attacked in the normal way ») :
                // on frappe comme un monstre, pas de tentative limitée par héros
                // — un coup qui ne suffit pas laisse le meuble ENTAMÉ, retentable
                // au tour suivant comme à celui-ci par un autre héros.
                foreach ($this->mobilier->attaquablesAdjacents($quete->carte, $px, $py) as $meuble) {
                    $pvRestants = MoteurMobilier::pvRestants($meuble['entree'], $meuble['type']);

                    $options[] = [
                        'id' => "attaquer_mobilier_{$meuble['index']}",
                        'libelle' => "Attaquer : {$meuble['nom']} ({$pvRestants} PV)",
                        'type' => 'attaquer_mobilier',
                        'parametres' => ['mobilier' => $meuble['index'], 'nom' => $meuble['nom']],
                    ];
                }

                // BRUME DE LA MORT (2026-10-23) — « not affected by normal weapons » : la frappe se joue au contact, avec
                // n'importe quelle arme, et ne fait rien sauf à la Lame des Esprits (`MoteurDanger::frapperAvecArme()`).
                // Offerte seulement au contact orthogonal ; le résolveur revérifie le contact et l'index.
                foreach (app(MoteurDanger::class)->brumesAuContact($quete->carte, $px, $py) as $brume) {
                    $options[] = [
                        'id' => "frapper_danger_{$brume['index']}",
                        'libelle' => "Frapper : {$brume['nom']}",
                        'type' => 'frapper_danger',
                        'parametres' => ['danger' => $brume['index'], 'nom' => $brume['nom']],
                    ];
                }

                // COCON (Jungles of Delthrak p. 4) — « A hero adjacent to a cocoon
                // can spend an action to destroy it » : la QUATRIÈME voie, une
                // action et aucun jet (`effet.detruit_par_action`). Pas de
                // créneau particulier : c'est l'ACTION du tour, comme frapper.
                foreach ($this->mobilier->detruisiblesParActionAdjacents($quete->carte, $px, $py) as $meuble) {
                    $options[] = [
                        'id' => "detruire_par_action_{$meuble['index']}",
                        'libelle' => "Détruire : {$meuble['nom']}",
                        'type' => 'detruire_par_action',
                        'parametres' => ['mobilier' => $meuble['index'], 'nom' => $meuble['nom']],
                    ];
                }

                // MUR DE GLACE (Ice Wall, plan glace phase 2) — l'option qui
                // manquait à `MoteurDread::endommagerMurDeGlace()` : écrite,
                // testée directement, mais aucune case n'était atteignable
                // depuis le menu (dette nommée par l'agent qui l'a écrite).
                // Couche DÉDIÉE `carte.grille['glace']` — jamais le catalogue
                // `terrains` : cette pose est un effet de sort en cours de
                // quête, posée et entretenue par `MoteurDread`, pas une entrée
                // du tirage statique de `AssembleurCarte::placerTerrains()`.
                //
                // ⚠ PAS de jet de Body (le mur n'oppose aucune défense
                // d'attribut) : `ResolveurTour::resoudreBriserGlace()` roule un
                // dé de COMBAT et n'accepte qu'un crâne, exactement le texte
                // de la carte — le précédent le plus proche pour la
                // CONSTRUCTION de l'option est la destruction de mobilier
                // juste au-dessus, pas son jet.
                foreach ($this->glaceAdjacente($quete->carte, $px, $py) as $cellule) {
                    $options[] = [
                        'id' => "briser_glace_{$cellule['x']}_{$cellule['y']}",
                        'libelle' => 'Frapper le mur de glace',
                        'type' => 'briser_glace',
                        'parametres' => ['x' => $cellule['x'], 'y' => $cellule['y']],
                    ];
                }

                // REPOUSSER UN ENNEMI (2026-08-24) — troisième emploi de
                // `attribut_body`, et le seul qui déplace une figure sans la
                // frapper.
                //
                // ⚠ La difficulté est les PV de Body du CATALOGUE de la
                // créature : 1 pour un gobelin, 10 pour un Seigneur ogre. Jamais
                // ses PV courants — un boss blessé n'est pas plus facile à
                // bousculer — ni son nom affiché, que l'habillage IA rebaptise.
                // Le plafond du groupe la ramène ensuite dans le jouable : on ne
                // promet pas « jamais un boss », on promet « il faut un colosse
                // et de la chance ».
                foreach ($this->ciblesRepoussables($quete, $personnage, $px, $py) as $poussee) {
                    $options[] = [
                        'id' => "repousser_{$poussee['instance_id']}",
                        'libelle' => "Repousser : {$poussee['nom']} — jet de Body (difficulté {$poussee['difficulte']})",
                        'type' => 'poussee',
                        'jet' => ['attribut' => 'body', 'difficulte' => $poussee['difficulte']],
                        'parametres' => ['instance_id' => $poussee['instance_id']],
                    ];
                }

                // ÉPREUVES — les ancrages à JET D'ATTRIBUT (2026-08-24).
                //
                // ⚠ Elles réutilisent `type: 'jet'`, et c'est tout l'intérêt :
                // l'avantage de contexte (`avantage_jet_mind`) et la relance
                // (`relance_jet_mind_rate`) arrivent gratuitement. C'est par
                // elles que le moteur émet enfin des jets `savoir` et
                // `social_peur`, sans quoi six talents de la grille ne se
                // déclenchent jamais.
                foreach ($this->epreuves->adjacentes($quete->carte, $px, $py, (int) $personnage->id) as $epreuve) {
                    // ⚠ On ne propose pas une épreuve dont on SAIT qu'elle ne
                    // peut rien rendre à ce héros : la tentative coûte le
                    // créneau d'action ET se consomme pour de bon. Voir
                    // `MoteurEpreuves::offre()` pour les trois mécaniques
                    // concernées et pourquoi le résolveur, lui, ne refuse pas.
                    if (! $this->epreuves->offre($epreuve, $quete, $personnage)) {
                        continue;
                    }

                    $difficulte = $epreuve['attribut'] === 'body'
                        ? DifficulteBody::plafonnee($quete, $epreuve['difficulte'])
                        : $epreuve['difficulte'];

                    $attribut = $epreuve['attribut'] === 'body' ? 'Body' : 'Mind';

                    $options[] = [
                        'id' => "epreuve_{$epreuve['index']}",
                        'libelle' => "{$epreuve['nom']} — jet de {$attribut} (difficulté {$difficulte})",
                        'type' => 'jet',
                        'jet' => [
                            'attribut' => $epreuve['attribut'],
                            'difficulte' => $difficulte,
                            'contexte' => $epreuve['contexte'],
                        ],
                        'parametres' => [
                            'epreuve' => $epreuve['index'],
                            'nom' => $epreuve['nom'],
                            'description' => $epreuve['description'],
                        ],
                    ];
                }

            }

            if ($actionInterdite) {
                // Paralysé : ni fouille de zone, ni trésor, ni technique du
                // Moine. Le déplacement et les portes, eux, ont déjà été
                // traités au-dessus.
                $options[] = ['id' => 'attendre', 'libelle' => 'Terminer le tour', 'type' => 'attente'];

                return ['situation' => 'Vous ne pouvez pas agir ce tour.', 'options' => $this->avecCreneaux($options, 0, $secondeFrappeEnAttente)];
            }

            // MODE ARÈNE (2026-11-09) : pas de fouille de zone dans le hall — ni piège caché, ni porte secrète à y
            // trouver, et la seule fouille du tournoi est celle d'un coffre, à la table 2d6 (livret F9528 p. 13,
            // lot T5). Retrait écrit, pas un oubli : `docs/plan-tournoi-worlds-end.md` §1.
            // SALLE QU'ON NE FOUILLE PAS (lot K5e, `regles.sans_fouille`) : aucune des quatre fouilles n'est offerte.
            $fouilleInterdite = $quete->fouilleInterditeEn($px, $py);

            if (! self::enArene($quete) && ! $fouilleInterdite) {
                $options[] = [
                    'id' => 'fouiller',
                    'libelle' => 'Fouiller la zone — jet de Mind',
                    'type' => 'jet',
                    'jet' => ['attribut' => 'mind', 'difficulte' => 1, 'contexte' => 'perception'],
                ];
            }

            // PARLER À LA PIERRE (Moine, Style de la Terre) : la même fouille,
            // mais qui ne peut pas rater. Voir `ResolveurTour::resoudreJet()`
            // pour la décision de portage — notre fouille cherche déjà pièges
            // ET portes secrètes en une action.
            $pierre = $this->styles->sourceActivable($personnage, $etat, 'fouille_complete');

            if ($pierre !== null && ! $fouilleInterdite) {
                $options[] = [
                    'id' => 'fouiller_pierre',
                    'libelle' => "{$pierre['nom']} — fouiller sans risque d'échec",
                    'type' => 'jet',
                    'jet' => ['attribut' => 'mind', 'difficulte' => 1, 'contexte' => 'perception'],
                    'parametres' => ['style' => 'fouille_complete'],
                ];
            }

            // Fouiller — trésor (doc 14 §3.2) : action SÉPARÉE, table
            // risque/récompense, offerte dans une salle « vide » non encore
            // fouillée (rencontres prévues nettoyées).
            if ($this->salleFouillableTresor($quete, $etat)) {
                $options[] = [
                    'id' => 'fouiller_tresor',
                    'libelle' => 'Fouiller — trésor',
                    'type' => 'fouille_tresor',
                ];

                // TRÉSOR CACHÉ (explorateur·Butin, lot B) : la même fouille — même salle, même entrée — qui tire deux
                // cartes et garde la meilleure. Une fois par quête : ne se propose qu'au nœud, et tant qu'il reste.
                if ($this->talents->disponible($personnage, $etat, 'fouille_meilleure_carte')) {
                    $options[] = [
                        'id' => 'fouiller_tresor_cache',
                        'libelle' => 'Fouiller — trésor caché : deux cartes, tu gardes la meilleure',
                        'type' => 'fouille_tresor_cache',
                    ];
                }

                // MARE (Pool of Water, Jungles of Delthrak p. 4) : « If a hero
                // searches for treasure in an area containing a pool of water,
                // they may choose to restore 1 lost Body Point INSTEAD of drawing
                // from the treasure deck. » La même fouille, un autre gain — donc
                // offerte au MÊME endroit que `fouiller_tresor` et sous les mêmes
                // conditions (la salle est « vide », ce héros ne l'a pas encore
                // fouillée). ⚠ Le menu n'offre pas ce que le résolveur refusera :
                // « restore 1 LOST Body Point » suppose un point perdu, donc rien
                // pour un héros au maximum.
                $mare = $this->mareOfferte($quete, $personnage, $etat);

                if ($mare !== null) {
                    $options[] = [
                        'id' => 'boire_mare',
                        'libelle' => "Boire à la mare — rendre {$mare['soin']} PV de Body, au lieu d'une carte de trésor",
                        'type' => 'boire_mare',
                        'parametres' => ['soin' => $mare['soin'], 'terrain' => $mare['nom']],
                    ];
                }

                // CHEMINÉE (First Light, FL-Q p. 7, *Healing Hearth*) : la même
                // fouille, le même endroit, les mêmes conditions que la Mare — et
                // la même règle de menu : seulement un héros qui a perdu un point
                // (`MoteurCheminee::soinOffert()`, la seule lecture de la règle).
                if ($this->cheminéeOfferte($quete, $personnage, $etat)) {
                    $options[] = [
                        'id' => 'soin_cheminee',
                        'libelle' => 'Se réchauffer à la cheminée — rendre '.MoteurCheminee::SOIN.' PV de Body, au lieu d\'une carte de trésor',
                        'type' => 'soin_cheminee',
                        'parametres' => ['soin' => MoteurCheminee::SOIN],
                    ];
                }
            }
        }

        // Terminer le tour tant qu'il RESTE un créneau (renonce au reste). Une
        // fois le tour joué (a_joue), aucune option : le tour est fini.
        // Donjon nettoyé : proposer de rentrer. La quête ne s'arrête plus d'elle
        // -même à la mort du dernier monstre — les héros gardent la main pour
        // fouiller ce qu'ils n'avaient pas encore vu (coffre à artefact, portes
        // secrètes), et c'est un vote de groupe qui clôt.
        //
        // L'option DISPARAÎT si un monstre errant surgit d'une fouille : il faut
        // d'abord le régler.
        // Gratuit comme une interaction : le combat est fini, il n'y a plus rien
        // à faire de son action — exiger un créneau libre n'ajouterait qu'un
        // tour d'attente. Seul un tour TERMINÉ ferme l'option.
        $peutSortir = $quete->sortieDisponible();

        // SALLE DE DÉPART (René, 2026-10-10 : « tous dans la salle de départ »,
        // remplace « sur l'escalier » du 2026-10-05). `quitter_donjon` n'est
        // offert que si TOUS les héros debout (les tombés ne comptent pas) sont
        // dans la salle qui contient l'escalier d'entrée. Décision publiée par le
        // serveur — l'option est présente ou non, et `quete.sortie` dit qui
        // manque (`EtatGroupe`) : le client ne recalcule rien.
        // ⚠ REPLI (décision 5 du plan escalier) : une carte SANS escalier
        // (campagne en cours) n'exige aucune position. La retraite n'est
        // JAMAIS concernée.
        $rassemblement = $quete->rassemblementDepart();
        $surEscalier = $rassemblement['rassemble'];

        // ⚠ Ni l'une ni l'autre tant qu'un VOTE est ouvert : les deux en
        // ouvrent un, et le résolveur refuse le second par un 422 « Un vote est
        // déjà en cours ». Constaté en partie réelle le 2026-08-30 — le menu
        // reproposait « Quitter le donjon » à chaque tour pendant que le vote
        // qu'il venait d'ouvrir attendait des bulletins, et le joueur se
        // heurtait au refus dix-sept fois de suite. C'est l'anti-patron que le
        // projet traque partout : le menu ne doit jamais offrir ce que le
        // résolveur refusera.
        $voteOuvert = VoteGroupe::enCours($quete->groupe_id);

        // MODE ARÈNE (2026-11-09) : on ne quitte pas le hall et on n'y bat pas en retraite — le combat finit quand une
        // équipe est éteinte (livret F9528 p. 12) ; l'abandon viendra du salon (lot A5). Les deux votes sont des
        // étapes de campagne (`EtapesCampagne::VOTE_SORTIE`, `VOTE_RETRAITE`) : le menu ne les offre donc jamais.
        $enArene = self::enArene($quete);

        // SORTIE CASE PAR CASE (mode classique) : pas de vote ni de rassemblement — le héros qui se tient sur une case de
        // sortie (les marches, ou la case devant la porte de sortie), objectif accompli, quitte le donjon lui-même
        // (`Quete::peutSortirEnPersonne()`, que le résolveur revalide). Le vote `quitter_donjon` n'est alors JAMAIS
        // offert : `EtapesCampagne` le ferme à ce mode.
        $parEscalier = $quete->sortieEnPersonne();
        // `$etat` est nul pour un héros qui n'est plus dans le donjon — celui qui vient justement d'en sortir, dont le
        // menu est recalculé avec ceux du groupe.
        // ⚠ Une FAUSSE porte de sortie encore inconnue reçoit la MÊME option, au même libellé (`Quete::sortieOfferte()`) :
        // c'est le résolveur qui dira qu'elle ne s'ouvre pas.
        // ⚠ Quitter le donjon prend l'ACTION (créneau par défaut de `sortie_en_personne` — le même que la fausse porte,
        // indiscernable) : déjà agi, l'option n'est pas offerte. Vu en partie d'agents le 2026-11-17 (lot X1) : offerte
        // après une fouille, puis refusée « Tu as déjà agi ce tour ».
        if ($parEscalier && ! $aJoue && $etat !== null && ! $etat->a_agi && ($offerte = $quete->sortieOfferte($etat)) !== null) {
            // LE VERROU DE LA SORTIE (René, 2026-11-20) : scellée ou sans la clé, rien n'est offert ; un jet à faire se dit
            // dans le libellé. `Classique\VerrouDeSortie`, le prédicat que le résolveur relit. Une fausse porte n'a pas de verrou.
            $verrous = app(\App\Partie\Classique\VerrouDeSortie::class);
            $statutSortie = $offerte === 'vraie' ? $verrous->statut($quete, $personnage) : \App\Partie\Classique\VerrouDeSortie::LIBRE;
            $jet = $offerte === 'vraie' ? $verrous->libelleDuJet($quete, $personnage) : null;
            if (! in_array($statutSortie, [\App\Partie\Classique\VerrouDeSortie::SCELLEE, \App\Partie\Classique\VerrouDeSortie::SANS_CLE], true)) {
                $options[] = [
                    'id' => 'sortir_donjon',
                    'libelle' => 'Quitter le donjon par '.$quete->nomDeLaSortieSous($etat).($jet !== null ? " ({$jet})" : ''),
                    'type' => 'sortie_en_personne',
                ];
            }
        }

        // L'INSUBSTANTIALITÉ (mode classique, lot E2 — G0053 q. 14) : deux usages de son tour, gratuits, avant le premier pas
        // (`Classique\Insubstantialite::usagesDuTour()`, que le résolveur relit). Le troisième est une réaction.
        if (! $aJoue && $etat !== null && $quete->estConstruite()) {
            $insub = app(\App\Partie\Classique\Insubstantialite::class);
            foreach ($insub->usagesDuTour($quete, $personnage, $etat) as $usage) {
                $restants = \App\Partie\Classique\Insubstantialite::restants($quete, $personnage);
                $options[] = [
                    'id' => 'insubstantiel_'.$usage,
                    'libelle' => ($usage === 'murs' ? 'Devenir insubstantiel : traverser les murs à ce déplacement'
                        : 'Devenir insubstantiel : '.\App\Partie\Classique\Insubstantialite::DES.' dés de déplacement de plus')." ({$restants} usage(s))",
                    'type' => 'insubstantiel',
                    'parametres' => ['usage' => $usage],
                ];
            }
        }

        // LES PASSAGES D'UN PAS (mode classique, lot E2 — First Light q. 8 D) : sur un bout, un pas de déplacement pour paraître sur
        // l'autre (`Classique\PassagesDUnPas::offerts()`, que le résolveur relit).
        if ($etat !== null && $quete->estConstruite() && ! $this->sorts->deplacementInterdit($personnage)
            && $this->pointsRestants($personnage, $etat) >= 1) {
            foreach (app(\App\Partie\Classique\PassagesDUnPas::class)->offerts($quete, $etat) as $passage) {
                $options[] = [
                    'id' => "passage_{$passage['k']}",
                    // Un miroir (lot E4) se traverse, il ne se passe pas : le libellé le dit.
                    'libelle' => ($passage['miroir'] ? 'Traverser le miroir' : 'Passer par le passage secret')." ({$passage['vers']['x']}, {$passage['vers']['y']})",
                    'type' => 'passage_d_un_pas',
                    'parametres' => ['passage' => $passage['k']],
                ];
            }
        }

        // LES MARQUEURS FOUILLABLES (mode classique, lot E2 — First Light q. 1, les éclaireurs tombés) : une ACTION, au contact
        // (`Classique\MarqueursFouillables::aPortee()`, que le résolveur relit).
        if (! $aJoue && $etat !== null && $quete->estConstruite()) {
            foreach (app(\App\Partie\Classique\MarqueursFouillables::class)->aPortee($quete, $etat) as $marqueur) {
                $options[] = [
                    'id' => "fouiller_marqueur_{$marqueur['x']}_{$marqueur['y']}",
                    'libelle' => \App\Partie\Classique\MarqueursFouillables::libelle($quete),
                    'type' => 'fouille_marqueur',
                    'parametres' => $marqueur,
                ];
            }
        }

        // LE REPAIRE DES VOLEURS (mode classique, lot E4 — Frozen Horror q. 10 K) : un objet clé volé, reposé sur sa case, se
        // reprend pour une ACTION, sur la case ou au contact (`Classique\RepaireDesVoleurs::aPortee()`, que le résolveur relit).
        if (! $aJoue && $etat !== null && $quete->estConstruite()) {
            foreach (app(\App\Partie\Classique\RepaireDesVoleurs::class)->aPortee($quete, $etat) as $objet) {
                $options[] = [
                    'id' => "reprendre_objet_{$objet['k']}",
                    'libelle' => "Reprendre : {$objet['nom']}",
                    'type' => 'reprendre_objet',
                    'parametres' => ['k' => $objet['k'], 'x' => $objet['x'], 'y' => $objet['y']],
                ];
            }
        }

        // LE MUR ILLUSOIRE (mode classique, lot E2 — G1504 q. 3 D) : le toucher, gratuit, s'il est à son contact
        // (`Classique\MursIllusoires::touchables()`, que le résolveur relit).
        if (! $aJoue && $etat !== null && $quete->estConstruite()) {
            foreach (app(\App\Partie\Classique\MursIllusoires::class)->touchables($quete, $etat) as $mur) {
                $options[] = [
                    'id' => "toucher_mur_{$mur['x']}_{$mur['y']}",
                    'libelle' => 'Toucher le mur',
                    'type' => 'toucher_mur_illusoire',
                    'parametres' => $mur,
                ];
            }
        }

        // LES OFFRES (mode classique, lot K6) : les choix que les notes de l'auteur ont déclarés, payables par CE héros
        // (`Reputation::payables()`, que le résolveur revalide). Geste libre.
        if (! $aJoue && $etat !== null && ! $etat->tombe && $quete->estConstruite()) {
            foreach (app(\App\Partie\Classique\Reputation::class)->payables($quete, $personnage) as $i => $offre) {
                $cout = array_filter([
                    (int) ($offre['cout']['or'] ?? 0) > 0 ? $offre['cout']['or'].' po' : null,
                    (int) ($offre['cout']['reputation'] ?? 0) > 0 ? $offre['cout']['reputation'].' jeton(s) de réputation' : null,
                ]);
                $options[] = [
                    'id' => 'offre_'.$i,
                    'libelle' => $offre['libelle'].($cout !== [] ? ' ('.implode(', ', $cout).')' : ''),
                    'type' => 'offre',
                    'parametres' => ['offre' => $i],
                ];
            }
        }

        // DÉGUISEMENT (mode classique, lot K6) : rendre son jeton, à tout moment de son tour. Geste libre.
        if (! $aJoue && $etat !== null && $etat->deguise) {
            $options[] = ['id' => 'retirer_deguisement', 'libelle' => 'Retirer son déguisement', 'type' => 'retirer_deguisement'];
        }

        // GLYPHES (mode classique, lot K6) : détruire un glyphe découvert de sa salle — `Glyphes::destructibles()`, la liste
        // que le résolveur revalide. Geste libre.
        if (! $aJoue && $etat !== null) {
            foreach (app(\App\Partie\Classique\Glyphes::class)->destructibles($quete, $etat, $personnage) as $glyphe) {
                $options[] = [
                    'id' => 'detruire_glyphe_'.$glyphe['id'],
                    'libelle' => $glyphe['detruit_par'] === \App\Partie\Classique\Glyphes::CHEMINEE
                        ? 'Jeter le glyphe au feu'
                        : 'Détruire le glyphe (parchemin-clé)',
                    'type' => 'detruire_glyphe',
                    'parametres' => ['glyphe' => $glyphe['id']],
                ];
            }
        }

        // QUÊTE DOUBLE (lot K5p, *The Frozen Horror* q. 9-10) : emprunter le passage vers l'autre moitié — le héros quitte le
        // plateau ; quand plus aucun héros debout n'y reste, la partie bascule. Même créneau que la sortie (l'action) :
        // déjà agi, rien n'est offert. `Quete::peutPasser()`, que le résolveur revalide.
        if (! $aJoue && $etat !== null && ! $etat->a_agi && $quete->peutPasser($etat)) {
            $options[] = [
                'id' => 'passer_double',
                'libelle' => 'Emprunter le passage : '.$quete->titreDeLAutreMoitie(),
                'type' => 'passage_double',
            ];
        }

        // LES AFFAIRES D'UN MORT (mode Heroic, lot H1b) : « can be picked up by any other hero in the room with you, no
        // action required » (livret de règles de First Light). Offertes au héros debout qui se tient dans la même salle
        // ou le même couloir (`ZoneFouille`) que la case du mort — la liste que `resoudreRamasserDepouille()` revalide.
        if (! $aJoue && $etat !== null && ! $etat->tombe && ! $etat->horsPlateau() && $quete->depouilles() !== []) {
            $zone = ZoneFouille::de((array) ($quete->carte?->grille ?? []), (int) $etat->position_x, (int) $etat->position_y);
            foreach ($quete->depouilles() as $depouille) {
                if ($zone->contient($depouille['x'], $depouille['y'])) {
                    $options[] = [
                        'id' => 'ramasser_'.$depouille['personnage_id'],
                        'libelle' => 'Ramasser les affaires de '.$depouille['nom'],
                        'type' => 'ramasser_depouille',
                        'parametres' => ['personnage_id' => $depouille['personnage_id']],
                    ];
                }
            }
        }

        // LA CHARGE (mode classique, lot K5k) : la prendre, debout, sur sa case ou au contact — `Charge::prenable()`, le
        // prédicat que le résolveur revalide. Interaction libre.
        $charge = app(\App\Partie\Classique\Charge::class);
        if (! $aJoue && $etat !== null && $charge->prenable($quete, $etat)) {
            $options[] = [
                'id' => 'prendre_charge',
                'libelle' => 'Prendre : '.$charge->etat($quete)['nom'],
                'type' => 'prendre_charge',
            ];
        }

        // LE VOTE DE SORTIE n'a de sens que là où l'étape est OUVERTE au groupe (`EtapesCampagne::VOTE_SORTIE`, lu par le même
        // prédicat que le résolveur, `VoteGroupe::lancerSortie()`). En classique il est FERMÉ : on quitte en personne, par une
        // case de sortie (lot E4, remarque 3). Une quête « passages » (miroir) sans escalier ni porte n'a donc aucune sortie à
        // proposer au groupe ; sa retraite reste `battre_en_retraite`, comme dans le livret.
        $voteDeSortieOuvert = $quete->groupe !== null && $quete->groupe->etapeOuverte(\App\Partie\Arene\EtapesCampagne::VOTE_SORTIE);

        if (! $enArene && ! $parEscalier && ! $aJoue && $peutSortir && $surEscalier && ! $voteOuvert && $voteDeSortieOuvert) {
            $options[] = [
                'id' => 'quitter_donjon',
                'libelle' => 'Quitter le donjon — proposer au groupe',
                'type' => 'sortie',
            ];
        }

        // BATTRE EN RETRAITE — sans aucune condition, et c'est tout l'intérêt
        // (René, 2026-08-21). `quitter_donjon` ci-dessus exige l'objectif
        // accompli ou le donjon vidé : il dit « on a fini », pas « ça tourne
        // mal ». Un groupe en train de perdre ne pouvait donc ni gagner ni
        // partir — constaté en campagne réelle, deux héros à terre et le boss
        // debout, la seule issue mécanique étant de tomber entièrement.
        // Décrocher doit rester possible au pire moment, sinon ce n'est pas une
        // retraite. Interaction libre comme la sortie : proposer ne coûte pas
        // son tour, et un héros qui a déjà joué garde le droit de le proposer
        // au prochain.
        if (! $enArene && ! $aJoue && ! $voteOuvert) {
            $options[] = [
                'id' => 'battre_en_retraite',
                'libelle' => 'Battre en retraite — proposer au groupe',
                'type' => 'retraite',
            ];
        }

        // VAGUE MONTANTE (Moine, Style de l'Eau) — « Activate this technique on
        // your turn to split your total movement roll before and after your
        // action. » Chez nous, agir après avoir ENTAMÉ son mouvement confisque
        // le reste (règle de René, 2026-08-07) : la technique lève exactement
        // cette confiscation. Gratuite en créneau, donc offerte tant que le
        // tour n'est pas fini — et inutile une fois qu'on a agi, d'où le filtre.
        $vague = $etat !== null && ! $aJoue && ! $aAgi
            ? $this->styles->sourceActivable($personnage, $etat, 'deplacement_scinde')
            : null;

        if ($vague !== null) {
            $options[] = [
                'id' => 'style_vague',
                'libelle' => "{$vague['nom']} — garder ton déplacement après avoir agi",
                'type' => 'style',
                'parametres' => ['style' => 'deplacement_scinde'],
            ];
        }

        // TROPHÉES D'ARÈNE (lot T4) : la potion et l'élan, pris dans la réserve du Challenger — publiés seulement quand le
        // résolveur les acceptera (blessé ; déplacement pas terminé ; réserve non vide), la liste des tuiles est la
        // liste blanche que `resoudreTropheeElan()` revalide.
        // ⚠ `estEnTournoi()` et non `$enArene` (cycle de vie) : une règle de COMBAT du tournoi, que le tournoi du mode
        // classique joue aussi (`docs/plan-tournoi-classique.md` §2) — oubliée au classement TC1, trouvée par la campagne
        // d'essai jouée par agents (2026-11-28).
        if ((bool) $quete->groupe?->estEnTournoi() && ! $aJoue && $etat !== null) {
            $reserve = app(\App\Partie\Arene\TropheesArene::class)->reserve($quete, \App\Partie\Arene\TropheesArene::CHALLENGER);

            if (in_array(\App\Partie\Arene\TropheesArene::POTION, $reserve, true) && (int) $personnage->pv_body < (int) $personnage->pv_body_max) {
                $options[] = ['id' => 'trophee_potion', 'libelle' => 'Boire une potion de trophée (+2 PV)', 'type' => 'trophee_potion'];
            }

            if ($reserve !== [] && $etat->deplacement_tour !== null && ! $etat->a_deplace) {
                $options[] = [
                    'id' => 'trophee_elan',
                    'libelle' => 'Élan — défausser un trophée pour +2 cases',
                    'type' => 'trophee_elan',
                    'parametres' => ['tuiles' => array_values(array_map(fn (string $t) => [
                        'cle' => $t,
                        'nom' => \App\Partie\Arene\TropheesArene::TUILES[$t]['libelle'],
                    ], array_unique($reserve)))],
                ];
            }
        }

        if (! $aJoue) {
            $options[] = ['id' => 'attendre', 'libelle' => 'Terminer le tour', 'type' => 'attente'];
        }

        // SECONDE FRAPPE EN ATTENTE : le menu n'ouvre QUE ce que le résolveur accepte pendant cette
        // frappe — tout ce qui n'est pas une action (mouvement, objet gratuit, interaction, attente) et
        // les seules frappes `attaque`. Le même prédicat que la porte du résolveur : `creneauOption()`
        // (son gate sur le créneau `action`) et `estSecondeFrappe()` (son `$bonusHeroisme`).
        if ($bonusAttaqueDisponible) {
            $options = array_values(array_filter(
                $options,
                static fn (array $option) => ResolveurTour::creneauOption((string) ($option['type'] ?? '')) !== 'action'
                    || ResolveurTour::estSecondeFrappe($option),
            ));
        }

        // FOSSE LONGUE (p. 6) : le héros dans le trou le DIT — la décision (seuil de sortie, malus) vient de `publier()`.
        $fosse = $enFosse && $etat !== null ? MoteurFosseLongue::publier($etat) : null;

        return [
            'situation' => $situationSecondeFrappe ?? ($aJoue
                ? 'Tour terminé — au tour des autres héros.'
                : ($fosse !== null
                    ? 'Vous êtes tombé dans la '.strtolower($fosse['nom']).' : un dé rouge de '
                        .implode(' ou ', $fosse['sortie_sur']).' pour vous hisser dehors, et un dé de combat de moins tant que vous y êtes.'
                    : 'Vous progressez dans le donjon.'.$this->consigneRassemblement($quete, $peutSortir, $rassemblement))),
            'options' => $this->avecCreneaux($options, $perteDeplacement, $secondeFrappeEnAttente),
        ];
    }

    /**
     * Consigne de rassemblement ajoutée à la situation : la sortie est ouverte
     * mais des héros debout ne sont pas dans la salle de départ. Même phrase que
     * `quete.sortie.consigne` ({@see Quete::consigneRassemblement()}).
     *
     * @param  array{actif: bool, rassemble: bool, absents: list<array{personnage_id: int, nom: string}>}  $rassemblement
     */
    private function consigneRassemblement(Quete $quete, bool $peutSortir, array $rassemblement): string
    {
        // Extraction : la personne à sauver doit être menée SUR l'escalier (distinct du
        // rassemblement des héros — René, 2026-10-10).
        // SORTIE CASE PAR CASE (mode classique) : pas de rassemblement — la consigne est celle de la sortie en personne.
        $consignes = array_filter([
            $quete->consigneExtraction(),
            $quete->sortieEnPersonne() ? $quete->consigneDeSortie() : ($peutSortir ? $quete->consigneRassemblement($rassemblement) : null),
        ]);

        return $consignes === [] ? '' : ' '.implode(' ', $consignes);
    }

    /**
     * Menu d'un ALLIÉ JOUÉ PAR SON JOUEUR (2026-10-04, chantier 3a) — second
     * menu reçu par la manette du héros qui le contrôle, juste après le sien
     * ({@see OrdreDuTour::acteurActif()}). Déplacement et attaque SEULEMENT —
     * « ni porte ni potion » (Ogre Horde p. 9) — avec les MÊMES règles que le
     * moteur appliquait hier tout seul (`ResolveurTour::jouerAllie()`,
     * conservée pour mémoire) : cible adjacente ou visible en ligne de mire
     * pour un allié à distance, sinon le chemin le plus court vers un
     * ennemi — sauf que c'est désormais le JOUEUR qui choisit QUEL ennemi,
     * pas le moteur. Le déplacement LIBRE (`se_deplacer_case_allie`, 2026-10-17)
     * s'ajoute à ce raccourci : les cases où il peut s'arrêter, à sa vitesse, sur la
     * même grille que le héros.
     *
     * @return array<string, mixed>
     */
    public function genererMenuAllie(Groupe $groupe, Quete $quete, GroupeMercenaire $allie): array
    {
        $merc = $allie->mercenaire;
        $nom = $merc?->nom ?? 'Allié';
        $options = [];

        if ($merc !== null && $allie->position_x !== null) {
            $ax = (int) $allie->position_x;
            $ay = (int) $allie->position_y;
            $diagonales = in_array('attaque_diagonale', (array) ($merc->capacites ?? []), true);
            $grille = FabriqueGrille::pour($quete, exceptMercenaireId: $allie->id);

            $monstres = $quete->instancesMonstres()
                ->where('etat', 'actif')->where('revele', true)
                ->whereNotNull('position_x')->with('monstre')->get();

            // Cibles attaquables SANS bouger : adjacentes (emprise comprise),
            // ou à distance en ligne de vue dégagée pour un allié à distance —
            // même garde que `ciblesPourArme()` côté héros.
            $cibles = [];
            foreach ($monstres as $m) {
                $e = $m->monstre->emprise();
                $adjacent = $grille->adjacenteAEmprise(
                    (int) $m->position_x, (int) $m->position_y, $e['l'], $e['h'], $ax, $ay, $diagonales,
                );
                $visible = ! $adjacent && $merc->aDistance() && $grille->ligneDeVueEmprise(
                    $ax, $ay, (int) $m->position_x, (int) $m->position_y, $e['l'], $e['h'], figuresBloquent: true,
                );

                if ($adjacent || $visible) {
                    $cibles[] = [
                        'id' => $m->id,
                        'type' => 'monstre',
                        'nom' => $m->nomAffiche(),
                        'nom_base' => $m->monstre->nom_base,
                        'distance' => ! $adjacent,
                    ];
                }
            }

            // Un allié sans dé d'attaque n'attaque pas (Sir Ragnar : « may not attack ») — le résolveur le refuse aussi.
            if (! $allie->a_agi && $cibles !== [] && (int) $merc->attaque > 0) {
                $options[] = [
                    'id' => 'attaquer_allie',
                    'libelle' => "Attaquer avec {$nom}",
                    'type' => 'attaque',
                    'parametres' => ['cibles' => $cibles],
                ];
            }

            // Déplacement : UNE destination par monstre qui n'est pas déjà
            // attaquable sans bouger — « approcher X », plutôt que la liste
            // de toutes les cases atteignables (même esprit que le pilotage
            // d'hier : rejoindre un ennemi précis, mais désormais choisi par
            // le joueur, pas deviné par le moteur).
            // Déplacement LIBRE (2026-10-17) : toute case où l'allié peut s'arrêter, à SA
            // vitesse — le point de passage du héros (`DeplacementHeros::destinationsAllie()`,
            // brouillard compris), pas une seconde règle. Sans monstre en vue, c'est elle
            // qui permet à l'allié de suivre le groupe d'une salle à l'autre.
            if (! $allie->a_deplace) {
                $cases = $this->deplacement->destinationsAllie($quete, $allie);

                if ($cases !== []) {
                    $options[] = [
                        'id' => 'se_deplacer_case_allie',
                        'libelle' => "Déplacer {$nom} sur la carte",
                        'type' => 'deplacement_case_allie',
                        'parametres' => ['portee' => $allie->vitesse(), 'destinations' => $cases],
                    ];
                }
            }

            // « Approcher X » : raccourci vers un monstre, calculé sur la MÊME grille de
            // passage que le déplacement libre (brouillard compris).
            if (! $allie->a_deplace) {
                $cibleIds = array_column($cibles, 'id');
                $grilleMvt = $this->deplacement->grilleAllie($quete, $allie);
                $destinations = [];

                foreach ($monstres as $m) {
                    if (in_array($m->id, $cibleIds, true)) {
                        continue; // déjà attaquable sans bouger
                    }

                    // ⚠ Offerte SEULEMENT si l'approche ABOUTIT : une case au contact
                    // où l'allié peut S'ARRÊTER, atteignable, et un pas réellement
                    // fait (`ApprocheAllie`, le même calcul que le résolveur). Le
                    // simple « un chemin existe » promettait aussi la case du
                    // contact déjà prise par un héros : l'allié s'arrêtait court.
                    $e = $m->monstre->emprise();
                    $trajet = $this->approche->trajet(
                        $grilleMvt, $ax, $ay, $allie->vitesse(),
                        (int) $m->position_x, (int) $m->position_y, $e['l'], $e['h'],
                    );

                    if ($trajet !== null) {
                        $destinations[] = ['cle' => "vers:{$m->id}", 'nom' => 'Approcher '.$m->nomAffiche()];
                    }
                }

                if ($destinations !== []) {
                    $options[] = [
                        'id' => 'se_deplacer_allie',
                        'libelle' => "Déplacer {$nom}",
                        'type' => 'deplacement_allie',
                        'parametres' => ['destinations' => $destinations],
                    ];
                }
            }
        }

        $options[] = [
            'id' => 'attendre_allie',
            'libelle' => "Terminer le tour de {$nom}",
            'type' => 'attente_allie',
        ];

        return [
            'situation' => "C'est le tour de {$nom}, votre allié — vous le contrôlez (ni porte, ni potion).",
            'allie_id' => $allie->id,
            'options' => $options,
        ];
    }

    /** MODE ARÈNE : la quête est-elle un combat d'arène ? Lu par les options de campagne que le menu retire au hall. */
    private static function enArene(\App\Models\Quete $quete): bool
    {
        return (bool) $quete->groupe?->estArene();
    }
}
