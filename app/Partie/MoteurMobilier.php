<?php

declare(strict_types=1);

namespace App\Partie;

use App\Engine\MotsClesMobilier;
use App\Engine\MotsClesQuete;
use App\Models\Carte;
use App\Models\Mobilier;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Piege;
use App\Models\Quete;
use RuntimeException;

/**
 * Fouille du MOBILIER de salle (doc 17).
 *
 * Un coffre, un tombeau, une armoire posés sur la carte sont des objets qu'on
 * ouvre — pas du décor (décision de René, 2026-08-07). Le drapeau
 * `mobiliers.fouillable` existait depuis la création de la table sans aucun
 * lecteur : sept types sur huit le portent, et aucun ne s'ouvrait. Un joueur
 * voyait un coffre au milieu de la salle et ne pouvait rien en faire.
 *
 * Un meuble se fouille **une fois par héros** (René, 2026-08-17), mais son
 * CONTENU EST FINI (René, 2026-11-07) : c'est un SAC DE JETONS — chaque
 * fouille en tire un, qui sort du sac, sauf « rien », qu'on y remet
 * (`exemplairesRestants()`) ; le meuble dont il ne reste que « rien » est
 * VIDE, retiré du menu. Le COFFRE (`un_seul_butin`) se fouille une
 * seule fois pour tout le groupe : son premier butin le vide. L'état vit dans
 * la grille de la carte (`mobilier[i].fouille_par`, `.tirees`, `.fouille`),
 * comme celui des portes, donc il survit aux snapshots sans nouvelle colonne.
 *
 * Le mobilier bloquant le passage, on le fouille depuis une case ADJACENTE :
 * on ne peut pas se tenir dessus.
 */
final class MoteurMobilier
{
    /**
     * Les MURS MAGIQUES du catalogue (carton *Magic Reference Chart* : « Wall of
     * Ice, Wall of Flame, and Wall of Stone ») — posés EN COURS DE QUÊTE par
     * `poserMurMagique()`, jamais par la génération (`AssembleurCarte` lit cette
     * même liste pour les écarter du tirage de mobilier). UNE liste, deux
     * lecteurs : la recopier aurait fait diverger les deux le jour d'un 4e mur.
     *
     * @var list<string>
     */
    public const MURS_MAGIQUES = ['Mur de Pierre', 'Mur de Glace', 'Mur de Feu'];

    /**
     * MEUBLES DU MODE CLASSIQUE SEULEMENT (René, 2026-11-19 : « les livrets sont maîtres en mode classique ») — posés par
     * les cartes construites des livrets, jamais tirés par la génération du mode RPG (`AssembleurCarte` lit cette liste
     * pour les écarter, comme les murs magiques) : la branche classique ne change rien au RPG. Testée dans les deux sens
     * (`MeublesClassiquesTest`) : chaque nom existe au catalogue.
     *
     * @var list<string>
     */
    public const RESERVES_AU_CLASSIQUE = ['Table du sorcier', 'Chevalet de torture', 'Cercueil'];

    /**
     * Les quatre directions d'un glissement, en décalage de case (`y` croît vers le sud, comme `Grille::cleArete()`).
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const DIRECTIONS_GLISSEMENT = ['n' => [0, -1], 'e' => [1, 0], 's' => [0, 1], 'o' => [-1, 0]];

    /**
     * LE GLISSEMENT D'UN MEUBLE — lecture seule : pourquoi la pièce NE PEUT PAS glisser d'une case dans cette direction, ou
     * `null` si elle le peut (ou si elle n'a plus rien à glisser : détruite, déjà retirée — rien ne la bloque alors).
     *
     * Une case d'arrivée LIBRE est une case du MÊME compartiment (la salle de la pièce, ou le couloir si elle en est un),
     * de sol, non occupée (figures, autres meubles, murs en arêtes : `FabriqueGrille::pour()` est la seule lecture de
     * l'occupation), sans piège, sans terrain, hors des escaliers et des portes d'accès, et sans terrain qui interdit l'arrêt. Une case d'arrivée qui n'est pas libre
     * n'est jamais forcée : la note reste armée (`NotesDeQuete::signaler()`), et la fouille peut être refaite plus tard.
     *
     * Les cases de la pièce elle-même ne comptent pas contre elle : elles se libèrent en glissant.
     *
     * @return ?string `null` ou un code : `direction_invalide`, `introuvable`, `hors_plateau`, `hors_salle`, `hors_sol`,
     *                 `case_occupee`, `terrain_interdit`
     */
    public function raisonGlissade(Quete $quete, int $index, string $direction): ?string
    {
        $entree = ((array) ($quete->carte?->grille ?? []))['mobilier'][$index] ?? null;

        if (! isset(self::DIRECTIONS_GLISSEMENT[$direction])) {
            return 'direction_invalide';
        }
        if (! is_array($entree)) {
            return 'introuvable';
        }
        if (self::estDetruite($entree)) {
            return null;
        }

        [$dx, $dy] = self::DIRECTIONS_GLISSEMENT[$direction];

        return $this->raisonArrivee($quete, $index, (int) $entree['x'] + $dx, (int) $entree['y'] + $dy);
    }

    /**
     * LE DÉPLACEMENT SUR UNE CASE CHOISIE (lot E4 suite, *First Light* q. 7) — la même lecture que la glissade, pour le coin de
     * destination donné : `null` si le meuble peut y aller (ou n'a plus rien à porter), sinon le code de la raison. Une case
     * égale à la case actuelle n'est pas un déplacement : `meme_case`.
     */
    public function raisonDeplacement(Quete $quete, int $index, int $x, int $y): ?string
    {
        $entree = ((array) ($quete->carte?->grille ?? []))['mobilier'][$index] ?? null;

        if (! is_array($entree)) {
            return 'introuvable';
        }
        if (self::estDetruite($entree)) {
            return null;
        }
        if ((int) $entree['x'] === $x && (int) $entree['y'] === $y) {
            return 'meme_case';
        }

        return $this->raisonArrivee($quete, $index, $x, $y);
    }

    /**
     * La lecture commune de la case d'arrivée d'une pièce (glissade ou déplacement), emprise `l × h` au coin `(x, y)` : même
     * compartiment, sol, libre (figures, meubles, pièges, terrain, accès, roche), jamais un terrain qui interdit l'arrêt.
     */
    private function raisonArrivee(Quete $quete, int $index, int $x, int $y): ?string
    {
        $grille = (array) ($quete->carte?->grille ?? []);
        $entree = $grille['mobilier'][$index];
        $l = (int) $entree['l'];
        $h = (int) $entree['h'];
        $propres = [];
        foreach (Grille::cellulesEmprise((int) $entree['x'], (int) $entree['y'], $l, $h) as $c) {
            $propres[$c['x'].','.$c['y']] = true;
        }

        $cases = (array) ($grille['cases'] ?? []);
        $salles = (array) ($grille['salles'] ?? []);
        $salleDeLaPiece = $entree['salle'] ?? null;
        $arrivee = Grille::cellulesEmprise($x, $y, $l, $h);

        // Les escaliers et les portes d'accès (entrée, sortie, passage) restent libres : un meuble ne se pose pas sur le chemin
        // par lequel les héros entrent ou sortent de la quête.
        $cellulesAcces = [];
        foreach (['entree', 'sortie', 'passage'] as $role) {
            foreach ((array) data_get($quete->acces, "{$role}.cases", []) as $c) {
                $cellulesAcces[((int) $c['x']).','.((int) $c['y'])] = true;
            }
        }

        // Les pièges et le terrain : ce qui occupe une case sans être une figure ni un meuble.
        $pieges = [];
        foreach ((array) ($grille['pieges'] ?? []) as $piege) {
            $pieges[((int) $piege['x']).','.((int) $piege['y'])] = true;
        }
        $terrains = [];
        foreach ((array) ($grille['terrain'] ?? []) as $tuile) {
            $terrains[((int) $tuile['x']).','.((int) $tuile['y'])] = true;
        }

        foreach ($arrivee as $c) {
            $cle = $c['x'].','.$c['y'];
            if (! isset($cases[$c['y']][$c['x']])) {
                return 'hors_plateau';
            }
            if (Salles::indexDe($salles, $c['x'], $c['y']) !== $salleDeLaPiece) {
                return 'hors_salle';
            }
            if (($cases[$c['y']][$c['x']] ?? 'm') !== 's') {
                return 'hors_sol';
            }
            if (isset($propres[$cle])) {
                continue;
            }
            if (isset($pieges[$cle]) || isset($terrains[$cle]) || isset($cellulesAcces[$cle])) {
                return 'case_occupee';
            }
        }

        // L'occupation (figures, meubles, roche franchissable ou non) : la même lecture que tout le moteur. Les cases de la
        // pièce y figurent comme obstacles : on les écarte en les comptant comme libres.
        $occupation = FabriqueGrille::pour($quete);
        foreach ($arrivee as $c) {
            if (isset($propres[$c['x'].','.$c['y']])) {
                continue;
            }
            if (! $occupation->estTraversable($c['x'], $c['y'])) {
                return 'case_occupee';
            }
            if ($occupation->arretInterdit($c['x'], $c['y'])) {
                return 'terrain_interdit';
            }
        }

        return null;
    }

    /**
     * POINT DE PASSAGE UNIQUE qui déplace un meuble posé — la SEULE écriture des coordonnées d'un meuble de la grille
     * pendant une quête (`carte.grille.mobilier[i]`). Un second chemin de déplacement ferait diverger ce que la carte de la
     * table montre, ce que la manette propose et ce que le moteur refuse. `Grille` n'est jamais réécrite : `FabriqueGrille`
     * relit le mobilier à chaque requête.
     *
     * Une pièce qui ne peut pas glisser n'est PAS déplacée (rien n'est écrit) ; la raison est rendue au fil.
     *
     * @return array{glisse: bool, raison: ?string, nom: ?string, de?: array{x: int, y: int}, vers?: array{x: int, y: int}}
     */
    public function glisser(Quete $quete, int $index, string $direction): array
    {
        $entree = ((array) ($quete->carte?->grille ?? []))['mobilier'][$index] ?? null;
        $nom = is_array($entree) ? Mobilier::find((int) $entree['mobilier_id'])?->nom : null;

        $raison = $this->raisonGlissade($quete, $index, $direction);
        if ($raison !== null || ! is_array($entree) || self::estDetruite($entree)) {
            return ['glisse' => false, 'raison' => $raison ?? 'detruit', 'nom' => $nom];
        }

        // Une glissade EST un déplacement d'une case : un seul point d'écriture, `deplacer()`.
        [$dx, $dy] = self::DIRECTIONS_GLISSEMENT[$direction];

        return $this->deplacer($quete, $index, (int) $entree['x'] + $dx, (int) $entree['y'] + $dy);
    }

    /**
     * POINT D'ÉCRITURE UNIQUE d'une case de meuble posé : `glisser()` (une case, dans une direction) et `deplacer()` (une case
     * choisie, lot E4 suite — `deplacer_meuble`) y passent. Le même contrôle que `raisonDeplacement()` ; une pièce qui ne peut pas
     * aller là n'est PAS déplacée. `glisse: true` quand la pièce a changé de case — le nom du champ est celui de la glissade.
     *
     * @return array{glisse: bool, raison: ?string, nom: ?string, de?: array{x: int, y: int}, vers?: array{x: int, y: int}}
     */
    public function deplacer(Quete $quete, int $index, int $x, int $y): array
    {
        $carte = $quete->carte;
        $grille = (array) ($carte?->grille ?? []);
        $entree = $grille['mobilier'][$index] ?? null;
        $nom = is_array($entree) ? Mobilier::find((int) $entree['mobilier_id'])?->nom : null;

        $raison = $this->raisonDeplacement($quete, $index, $x, $y);
        if ($raison !== null || ! is_array($entree) || self::estDetruite($entree)) {
            return ['glisse' => false, 'raison' => $raison ?? 'detruit', 'nom' => $nom];
        }

        $de = ['x' => (int) $entree['x'], 'y' => (int) $entree['y']];
        $vers = ['x' => $x, 'y' => $y];

        $grille['mobilier'][$index]['x'] = $x;
        $grille['mobilier'][$index]['y'] = $y;
        $carte->update(['grille' => $grille]);

        return ['glisse' => true, 'raison' => null, 'nom' => $nom, 'de' => $de, 'vers' => $vers];
    }

    /**
     * ÉLÉMENT-OBJECTIF de la quête FINALE d'une boîte (René, 2026-10-09) :
     * `boîte du bestiaire => nom du meuble attaquable à détruire`. *Wizards of
     * Morcar* se gagne en détruisant le Haut Autel (G1504 p. 39, quête 10) ;
     * le Crystal Cluster de *Jungles of Delthrak* viendra ici le jour où René
     * le décidera. UNE liste, deux lecteurs : `AssembleurCarte` (qui le pose à
     * coup sûr dans la salle du boss et le désigne par `objectif: true`, tout en
     * l'écartant du tirage de décor aléatoire) et ses tests. Testée DANS LES DEUX SENS
     * (`ObjectifDetruireElementTest`) : chaque nom existe au catalogue,
     * attaquable, de la boîte déclarée.
     *
     * @var array<string, string>
     */
    public const ELEMENT_OBJECTIF_FINAL = ['wizards_of_morcar' => 'Haut Autel'];

    /**
     * L'élément désigné comme OBJECTIF dans la grille d'une carte — la clé
     * `objectif: true` d'une entrée de `grille.mobilier` (état DURABLE, posé à
     * l'assemblage). POINT DE PASSAGE UNIQUE : `Quete::elementObjectif()` et le
     * résolveur d'attaque le lisent ici, jamais en refaisant la boucle.
     *
     * @param  array<string, mixed>  $grille
     * @return array{index: int, entree: array<string, mixed>}|null
     */
    public static function elementObjectif(array $grille): ?array
    {
        foreach ((array) ($grille['mobilier'] ?? []) as $index => $entree) {
            if (is_array($entree) && ! empty($entree['objectif'])) {
                return ['index' => (int) $index, 'entree' => $entree];
            }
        }

        return null;
    }

    /**
     * Meubles fouillables, non encore fouillés, orthogonalement adjacents à
     * (x, y) — index dans la grille + entrée + libellé du catalogue.
     *
     * @return list<array{index: int, entree: array<string, mixed>, nom: string}>
     */
    public function fouillablesAdjacents(Carte $carte, int $x, int $y, ?int $personnageId = null): array
    {
        $entrees = (array) ($carte->grille['mobilier'] ?? []);

        if ($entrees === []) {
            return [];
        }

        $catalogue = Mobilier::query()
            ->whereIn('id', collect($entrees)->pluck('mobilier_id')->filter()->unique())
            ->get(['id', 'nom', 'fouillable', 'effet'])
            ->keyBy('id');

        $trouves = [];

        foreach ($entrees as $index => $entree) {
            $type = $catalogue[$entree['mobilier_id'] ?? 0] ?? null;

            // Un FAUX coffre (Dreadshifter déguisé) ne s'ouvre pas : qui
            // s'en approche déclenche l'embuscade avant de pouvoir le fouiller.
            if ($type === null || ! $type->fouillable || self::estDetruite($entree)
                || MoteurEmbuscade::estFauxMeuble($entree)
                || self::dejaFouille($entree, $personnageId)) {
                continue;
            }

            if ($this->adjacentAEmprise($entree, $x, $y, $carte)) {
                $trouves[] = [
                    'index' => (int) $index,
                    'entree' => $entree,
                    'nom' => (string) $type->nom,
                    'type' => $type,
                ];
            }
        }

        return $trouves;
    }

    /**
     * Ce héros a-t-il déjà fouillé ce meuble ?
     *
     * UNE FOIS PAR HÉROS depuis le 2026-08-17 (décision de René), comme une
     * salle : le premier arrivé n'épuise plus la pièce pour tout le groupe.
     *
     * ⚠ L'ancien drapeau booléen `fouille` est encore lu, et il vaut pour TOUT
     * LE MONDE : une quête déjà en cours au moment du changement garde des
     * meubles marqués ainsi, et les rouvrir d'un coup aurait rendu à ses héros
     * une fouille qu'ils avaient déjà dépensée.
     *
     * @param  array<string, mixed>  $entree
     */
    private static function dejaFouille(array $entree, ?int $personnageId): bool
    {
        if (self::estVide($entree)) {
            return true; // vidé pour le groupe (contenu épuisé, ou format ancien)
        }

        if ($personnageId === null) {
            return false;
        }

        return in_array($personnageId, array_map('intval', (array) ($entree['fouille_par'] ?? [])), true);
    }

    /**
     * Marque le meuble comme fouillé PAR CE HÉROS — les autres gardent la leur.
     *
     * On empile les identifiants dans `fouille_par` plutôt que de poser un
     * booléen : c'est le même mécanisme que `quetes.tresors_fouilles` pour les
     * salles, et pour la même raison — le premier fouilleur ne doit pas fermer
     * la pièce à ses compagnons.
     */
    public function marquerFouille(Carte $carte, int $index, int $personnageId): void
    {
        $grille = $carte->grille;

        if (! isset($grille['mobilier'][$index])) {
            return;
        }

        $deja = array_map('intval', (array) ($grille['mobilier'][$index]['fouille_par'] ?? []));
        $grille['mobilier'][$index]['fouille_par'] = array_values(array_unique([...$deja, $personnageId]));

        $carte->update(['grille' => $grille]);
    }

    /**
     * Le meuble est-il VIDE pour tout le groupe ? Le drapeau `fouille` de la grille, qui disait « épuisé pour le
     * groupe » dans le format d'avant le 2026-08-17, dit la même chose depuis le contenu fini (2026-11-07) : il
     * est posé par `noterTirage()` quand le dernier butin est sorti. Un seul drapeau, un seul lecteur — le menu
     * (`fouillablesAdjacents()`) et la destruction (`ResolveurTour::fracasserMobilier()`) le lisent ici.
     *
     * @param  array<string, mixed>  $entree  une entrée de `grille.mobilier`
     */
    public static function estVide(array $entree): bool
    {
        return ! empty($entree['fouille']);
    }

    /**
     * LE COFFRE (René, 2026-11-07 : « fouillé seulement 1 fois avec 1 résultat seulement (artefact ou or) ») :
     * le premier BUTIN le vide pour tout le groupe. Un piège n'est pas un butin — il garde le trésor, ne le
     * remplace pas (RB p. 18-19 : le meuble « redevient fouillable normalement ») ; c'est le résolveur qui rend
     * alors sa fouille au héros (`rendreFouille()`).
     */
    public static function unSeulButin(?Mobilier $type): bool
    {
        return ! empty($type?->effet['un_seul_butin']);
    }

    /**
     * Combien de fois chaque entrée de la table est déjà sortie de CE meuble (`grille.mobilier[i].tirees`,
     * index de l'entrée dans `effet.fouille` => compte).
     *
     * @param  array<string, mixed>  $entree
     * @return array<int, int>
     */
    public static function tireesDe(array $entree): array
    {
        $tirees = [];

        foreach ((array) ($entree['tirees'] ?? []) as $i => $n) {
            $tirees[(int) $i] = (int) $n;
        }

        return $tirees;
    }

    /**
     * CONTENU FINI (René, 2026-11-07) : combien d'EXEMPLAIRES de cette entrée restent dans ce meuble. Le meuble se lit
     * comme un SAC DE JETONS (René : « 3 potions + piège + rien ») : chaque fouille en tire un, le jeton tiré sort du
     * sac — sauf « rien », qui y retourne toujours (1 exemplaire, inépuisable). Une entrée vaut `fois` jetons (1 par
     * défaut ; la Table des brasseurs en porte 3, « three potions can be found », G0053 p. 13), chacun du poids de
     * l'entrée : trois potions se trouvent trois fois plus souvent qu'une, et de moins en moins à mesure qu'on les prend.
     *
     * @param  array<string, mixed>  $entreeTable
     * @param  array<int, int>  $tirees
     */
    private static function exemplairesRestants(array $entreeTable, int $i, array $tirees): int
    {
        if (($entreeTable['issue'] ?? 'rien') === 'rien') {
            return 1;
        }

        return max(0, max(1, (int) ($entreeTable['fois'] ?? 1)) - ($tirees[$i] ?? 0));
    }

    /**
     * Reste-t-il à ce meuble un résultat autre que « rien », admis par le thème du groupe ? Sinon il est vide.
     *
     * @param  array<int, int>  $tirees
     * @param  list<string>  $boitesDuTheme
     */
    public function resteUnButin(Mobilier $type, array $tirees, array $boitesDuTheme = []): bool
    {
        foreach ((array) ($type->effet['fouille'] ?? []) as $i => $e) {
            if (is_array($e) && (int) ($e['poids'] ?? 0) > 0 && ($e['issue'] ?? 'rien') !== 'rien'
                && self::exemplairesRestants($e, (int) $i, $tirees) > 0 && $this->admisParLeTheme($e, $boitesDuTheme)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inscrit qu'une entrée de la table est sortie de ce meuble, et le VIDE pour le groupe si `$vider`
     * (`estVide()`). `$entreeTable` à `null` : rien à compter (le coffre de la quête, qui ne tire pas dans la table).
     */
    public function noterTirage(Carte $carte, int $index, ?int $entreeTable, bool $vider): void
    {
        $grille = $carte->grille;

        if (! isset($grille['mobilier'][$index])) {
            return;
        }

        if ($entreeTable !== null) {
            $tirees = self::tireesDe($grille['mobilier'][$index]);
            $tirees[$entreeTable] = ($tirees[$entreeTable] ?? 0) + 1;
            $grille['mobilier'][$index]['tirees'] = $tirees;
        }

        if ($vider) {
            $grille['mobilier'][$index]['fouille'] = true;
        }

        $carte->update(['grille' => $grille]);
    }

    /**
     * Rend sa fouille à ce héros (le piège d'un coffre `un_seul_butin` : il a gardé le trésor, il ne l'a pas pris).
     */
    public function rendreFouille(Carte $carte, int $index, int $personnageId): void
    {
        $grille = $carte->grille;

        if (! isset($grille['mobilier'][$index])) {
            return;
        }

        $grille['mobilier'][$index]['fouille_par'] = array_values(array_filter(
            array_map('intval', (array) ($grille['mobilier'][$index]['fouille_par'] ?? [])),
            fn (int $id) => $id !== $personnageId,
        ));

        $carte->update(['grille' => $grille]);
    }

    /**
     * Tire le butin d'un meuble dans SA table (`mobiliers.effet.fouille`), et
     * rend une carte de la même forme que celles du deck de fouille — pour que
     * `ResolveurTour::appliquerButin()` l'applique sans rien savoir d'où elle
     * vient.
     *
     * Tirage PONDÉRÉ (`poids`), et non uniforme : c'est ce qui permet à un
     * coffre de payer souvent et à un trône de décevoir la moitié du temps.
     *
     * Un meuble sans table déclarée rend `rien` — un catalogue incomplet ne doit
     * pas fabriquer de butin fantôme.
     *
     * CONTENU FINI (2026-11-07) : `$tirees` (`tireesDe()` de CE meuble) retire de la table les jetons déjà sortis
     * (`exemplairesRestants()`), AVANT le tirage pondéré : une entrée pèse son `poids` × ses exemplaires restants, et
     * les autres se partagent la chance libérée.
     * La carte rendue porte `table_index`, l'index de l'entrée tirée dans `effet.fouille`, pour que l'appelant la
     * compte (`noterTirage()`) ; il le retire avant de publier.
     *
     * @param  array<int, int>  $tirees
     * @return array<string, mixed>
     */
    public function tirerButin(Mobilier $type, int $niveauMoyen = 1, array $tagsAccessibles = [], array $boitesDuTheme = [], array $tirees = []): array
    {
        // THÈME DU GROUPE (2026-10-29) : une pièce BOÎTÉE ne sort que sous sa boîte — `BestiaireGroupe::duGroupe($groupe)->boites`,
        // le même prédicat que l'artefact du coffre (`DeckFouille::choisirArtefact()`). Une entrée boîtée hors thème n'existe pas
        // pour CE tirage : elle sort du tableau AVANT le tirage pondéré, pour que les autres entrées gardent leur poids. Sans
        // `$boitesDuTheme`, seules les pièces SANS boîte restent admises (échec fermé).
        $table = [];

        foreach ((array) ($type->effet['fouille'] ?? []) as $i => $e) {
            $restants = is_array($e) ? self::exemplairesRestants($e, (int) $i, $tirees) : 0;

            if ($restants > 0 && (int) ($e['poids'] ?? 0) > 0 && $this->admisParLeTheme($e, $boitesDuTheme)) {
                $table[] = ['poids' => (int) $e['poids'] * $restants] + $e + ['table_index' => (int) $i];
            }
        }

        if ($table === []) {
            return ['issue' => 'rien', 'sans_table' => true];
        }

        $total = array_sum(array_map(fn ($e) => (int) $e['poids'], $table));
        $tirage = random_int(1, $total);
        $entree = $table[0];

        foreach ($table as $candidate) {
            $tirage -= (int) $candidate['poids'];

            if ($tirage <= 0) {
                $entree = $candidate;
                break;
            }
        }

        return $this->carteDepuisEntree($entree, $niveauMoyen, $tagsAccessibles, $boitesDuTheme)
            + ['table_index' => $entree['table_index']];
    }

    /**
     * Une entrée de table est-elle admise sous le thème de ce groupe ? Un PIÈGE nommé ou un OBJET nommé porte sa boîte sur
     * SA ligne du catalogue (`pieges.boite`, `objets.boite`) : il n'entre dans la table que si cette boîte est jouée. Une
     * entrée sans nom, ou dont la ligne n'existe pas, reste admise (fail open, comme partout ici). Les entrées à CATÉGORIE
     * ne sont pas filtrées ici : leur vivier l'est (`carteDepuisEntree()`), pièce par pièce.
     *
     * @param  array<string, mixed>  $entree
     * @param  list<string>  $boitesDuTheme
     */
    private function admisParLeTheme(array $entree, array $boitesDuTheme): bool
    {
        if (($entree['issue'] ?? null) === 'piege') {
            $boite = Piege::query()->where('nom', (string) ($entree['piege'] ?? ''))->value('boite');

            return $boite === null || in_array($boite, $boitesDuTheme, true);
        }

        if (($entree['issue'] ?? null) === 'objet' && isset($entree['objet'])) {
            $boite = Objet::query()->where('nom', (string) $entree['objet'])->value('boite');

            return $boite === null || in_array($boite, $boitesDuTheme, true);
        }

        return true;
    }

    /**
     * Traduit une entrée de table en carte de butin.
     *
     * @param  array<string, mixed>  $entree
     * @param  list<string>  $boitesDuTheme  boîtes jouées par le groupe — une pièce boîtée hors de ces boîtes n'est jamais tirée
     * @return array<string, mixed>
     */
    private function carteDepuisEntree(array $entree, int $niveauMoyen, array $tagsAccessibles = [], array $boitesDuTheme = []): array
    {
        $issue = (string) ($entree['issue'] ?? 'rien');

        if ($issue === 'tresor') {
            [$min, $max] = array_pad((array) ($entree['or'] ?? []), 2, null);
            $min = max(0, (int) ($min ?? 0));
            $max = max($min, (int) ($max ?? $min));

            return ['issue' => 'tresor', 'or' => random_int($min, $max)];
        }

        if ($issue === 'monstre') {
            // CERCUEIL (*Return of the Witch Lord* p. 4-5 : « may contain an undead creature »). Le livret ne
            // nomme aucune créature : le mort-vivant est tiré À ÉGALITÉ dans la liste de l'entrée (Squelette,
            // Zombie, Momie — les trois morts-vivants de base). Le nom voyage avec la carte, comme le piège.
            $vivants = array_values((array) ($entree['monstres'] ?? []));

            if ($vivants === []) {
                return ['issue' => 'rien'];
            }

            return ['issue' => 'monstre', 'monstre' => (string) $vivants[random_int(0, count($vivants) - 1)]];
        }

        if ($issue === 'piege') {
            // Le NOM voyage avec la carte : `appliquerButin()` le résout en
            // catalogue. Lire « Piège de coffre » en ouvrant un tombeau casserait
            // la fiction, et le barème est le même de toute façon.
            return ['issue' => 'piege', 'piege' => (string) ($entree['piege'] ?? '')];
        }

        if ($issue === 'objet' && isset($entree['objet'])) {
            // OBJET NOMMÉ (potion de fortune, Spirit Queen's Torment, G0053 p. 13) : la table désigne la pièce, elle ne tire
            // pas dans une catégorie. Le catalogue la donne telle quelle, sans tirage de rareté.
            // Le thème est filtré en amont, DANS LA TABLE (`admisParLeTheme()`) : un seul point de passage, pas de copie ici.
            $nomme = Objet::query()->where('nom', (string) $entree['objet'])->first();

            return $nomme === null
                ? ['issue' => 'rien', 'objet_indisponible' => true]
                : ['issue' => 'objet', 'objet_id' => (int) $nomme->id, 'rarete' => $nomme->rarete];
        }

        if ($issue === 'objet') {
            // ⚠ Jamais un `unique` : les artefacts n'ont qu'une seule source,
            // le coffre désigné de la quête, et ils sont uniques PAR GROUPE.
            // Un meuble qui en distribuerait viderait cette règle.
            $vivier = Objet::query()
                ->whereIn('categorie', (array) ($entree['categories'] ?? []))
                ->where('rarete', '!=', 'unique')
                // THÈME (2026-10-29) : un objet BOÎTÉ ne sort du butin que sous sa boîte — les potions de Delthrak et de
                // Morcar ne tombent plus des meubles hors de leur thème. Même prédicat que `DeckFouille::choisirArtefact()`.
                ->where(fn ($q) => $q->whereNull('boite')->orWhereIn('boite', $boitesDuTheme));

            // ⚠ On écarte ce que PERSONNE sur place ne peut utiliser (décision
            // de René, 2026-08-17). Trois potions sont réservées au Barbare,
            // deux à l'Elfe : sans cette garde, un groupe sans barbare passait
            // sa campagne à trouver des potions de rage guerrière — un butin qui
            // n'est ni jouable, ni revendable en quête, et qui prend une place
            // dans le sac.
            //
            // Même règle que les artefacts de classe (`DeckFouille`), et elle
            // vit désormais au même endroit qu'eux : `Equipement`. Liste vide =
            // aucune restriction (fail open), comme partout ailleurs ici.
            if ($tagsAccessibles !== []) {
                $vivier->where(fn ($q) => $q->whereNull('tag_equipement')
                    ->orWhere('tag_equipement', '')
                    ->orWhereIn('tag_equipement', $tagsAccessibles));
            }

            // TIRAGE EN DEUX TEMPS (rareté pondérée par le niveau moyen, puis la pièce
            // uniformément dans cette rareté) : décidé le 2026-08-17 (décision de René).
            // Le geste vit dans `TirageButin`, le même point de passage que l'épreuve du
            // Grimoire. Le tirage uniforme sur tout le vivier rendait une Potion de
            // restauration supérieure (800 po) aussi souvent qu'une Potion de soin (100).
            $objet = TirageButin::objetSelonRarete($vivier, $niveauMoyen);

            return $objet === null
                ? ['issue' => 'rien', 'objet_indisponible' => true]
                : ['issue' => 'objet', 'objet_id' => (int) $objet->id, 'rarete' => $objet->rarete];
        }

        return ['issue' => 'rien'];
    }

    /**
     * (x, y) touche-t-il l'EMPRISE du meuble par un côté ?
     *
     * L'emprise compte, pas l'origine : un tombeau 1×2 se fouille depuis l'une
     * ou l'autre de ses deux cases voisines, sans quoi la moitié d'un grand
     * meuble serait inatteignable.
     *
     * @param  array<string, mixed>  $entree
     */
    /**
     * Meubles DESTRUCTIBLES, encore debout, que ce héros n'a pas encore tenté
     * de mettre en pièces, orthogonalement adjacents à (x, y).
     *
     * Miroir exact de `fouillablesAdjacents()` — même géométrie, même forme de
     * retour — parce que les deux options naissent au même endroit du menu et
     * doivent se comporter pareil.
     *
     * ⚠ `difficulte_destruction` à `null` = INDESTRUCTIBLE : le tombeau est un
     * sarcophage de pierre. On ne propose pas une action qu'aucun jet ne peut
     * gagner.
     *
     * @return list<array{index: int, entree: array<string, mixed>, nom: string, type: Mobilier}>
     */
    public function destructiblesAdjacents(Carte $carte, int $x, int $y, ?int $personnageId = null): array
    {
        $entrees = (array) ($carte->grille['mobilier'] ?? []);

        if ($entrees === []) {
            return [];
        }

        $catalogue = Mobilier::query()
            ->whereIn('id', collect($entrees)->pluck('mobilier_id')->filter()->unique())
            ->whereNotNull('difficulte_destruction')
            ->get(['id', 'nom', 'fouillable', 'difficulte_destruction', 'effet'])
            ->keyBy('id');

        $trouves = [];

        foreach ($entrees as $index => $entree) {
            $type = $catalogue[$entree['mobilier_id'] ?? 0] ?? null;

            if ($type === null || self::estDetruite($entree) || MoteurEmbuscade::estFauxMeuble($entree)
                || self::dejaTenteeDestruction($entree, $personnageId)) {
                continue;
            }

            if ($this->adjacentAEmprise($entree, $x, $y, $carte)) {
                $trouves[] = [
                    'index' => (int) $index,
                    'entree' => $entree,
                    'nom' => (string) $type->nom,
                    'type' => $type,
                ];
            }
        }

        return $trouves;
    }

    /**
     * La pièce a-t-elle été mise en pièces ?
     *
     * ⚠ Une pièce détruite reste DANS la grille, marquée `detruit`, au lieu
     * d'en être retirée. Deux raisons, et la seconde a failli mordre :
     *  - les index de `mobilier[]` servent d'identifiant d'option dans le menu
     *    (`detruire_mobilier_{index}`), et retirer une entrée décale tous les
     *    suivants — un menu périmé viserait alors le mauvais meuble ;
     *  - un tableau PHP troué se sérialise en OBJET JSON, plus en liste, et le
     *    front qui itère `carte.mobilier` recevrait soudain autre chose.
     *
     * C'est le même choix que les portes, qui gardent leur entrée et changent
     * d'`etat`.
     *
     * @param  array<string, mixed>  $entree
     */
    public static function estDetruite(array $entree): bool
    {
        return (bool) ($entree['detruit'] ?? false);
    }

    /**
     * Ce héros a-t-il déjà tenté de détruire cette pièce ?
     *
     * UNE TENTATIVE PAR HÉROS (décision de René, 2026-08-24) : l'échec ferme
     * l'option à celui qui a essayé, jamais à ses compagnons. Le prix réel est
     * le créneau d'action, et la troupe finit par y arriver — même patron que la
     * fouille (`fouille_par`), et que `quetes.tresors_fouilles` pour les salles.
     *
     * @param  array<string, mixed>  $entree
     */
    public static function dejaTenteeDestruction(array $entree, ?int $personnageId): bool
    {
        if ($personnageId === null) {
            return false;
        }

        return in_array(
            $personnageId,
            array_map('intval', (array) ($entree['destruction_par'] ?? [])),
            true,
        );
    }

    /** Inscrit la tentative de ce héros — réussie ou non, elle est dépensée. */
    public function marquerTentativeDestruction(Carte $carte, int $index, int $personnageId): void
    {
        $grille = $carte->grille;

        if (! isset($grille['mobilier'][$index])) {
            return;
        }

        $deja = array_map('intval', (array) ($grille['mobilier'][$index]['destruction_par'] ?? []));
        $grille['mobilier'][$index]['destruction_par'] = array_values(array_unique([...$deja, $personnageId]));

        $carte->update(['grille' => $grille]);
    }

    /**
     * Met la pièce en pièces : elle cesse de bloquer le mouvement ET la vue.
     *
     * Un seul drapeau suffit parce que `FabriqueGrille::pour()` tient la boucle
     * UNIQUE du mobilier de tout le moteur — une pièce ignorée là l'est pour le
     * déplacement, le ciblage et la ligne de vue d'un seul geste.
     *
     * ⚠ Aucun risque pour l'invariant de connectivité, à l'inverse d'un meuble
     * qu'on POUSSERAIT : retirer un obstacle ne peut qu'ouvrir le donjon.
     */
    public function detruire(Carte $carte, int $index, ?Personnage $par = null): void
    {
        $grille = $carte->grille;

        if (! isset($grille['mobilier'][$index])) {
            return;
        }

        $grille['mobilier'][$index]['detruit'] = true;

        $carte->update(['grille' => $grille]);
        $this->signalerDestruction($carte, $index, $par);
    }

    /**
     * NOTE DE QUÊTE (mode classique, lot E1) : un meuble vient d'être détruit — « the Dread chests », « destroy the High
     * Altar » (G1504 q. 8, 10). Les meubles d'une quête construite sont posés dans l'ordre du document
     * (`CarteConstruite::produire()`) : l'index de la grille EST l'index de `quete.mobilier`. Les deux voies de
     * destruction (`detruire()`, `infligerDegats()`) passent par ici, et elles seules.
     */
    private function signalerDestruction(Carte $carte, int $index, ?Personnage $par = null): void
    {
        $quete = $carte->quete;
        if ($quete !== null && $quete->estConstruite()) {
            // Lot E2 (*Jungles of Delthrak*, les cocons) : aussi la SALLE du meuble (« for each cocoon a hero destroys » — quel
            // qu'il soit, dans la salle), et le héros qui l'a détruit, à qui la note donne ce qu'il trouve.
            $entree = (array) ($carte->grille['mobilier'][$index] ?? []);
            $salle = isset($entree['x'], $entree['y'])
                ? \App\Partie\Salles::indexDe((array) ($carte->grille['salles'] ?? []), (int) $entree['x'], (int) $entree['y'])
                : null;
            app(\App\Partie\Classique\NotesDeQuete::class)->signaler($quete, MotsClesQuete::MEUBLE_DETRUIT,
                ['mobilier' => $index, 'salle' => $salle], $par);
        }
    }

    /**
     * Cette salle contient-elle un meuble de ce TYPE, encore debout (ni
     * détruit) ?
     *
     * Point de passage pour toute règle qui se déclenche par la PRÉSENCE d'un
     * meuble dans la salle plutôt que par son adjacence — *Sly Storage*
     * (FL-Q p. 7, First Light) est la première : « la salle avec une armoire »
     * est un fait sur la SALLE, pas un meuble qu'on fouille soi-même, donc ni
     * `fouillablesAdjacents()` ni `destructiblesAdjacents()` (tous deux
     * géométriques, centrés sur le héros) ne répondent à la question.
     *
     * ⚠ Une pièce `detruit` ne compte plus : une armoire mise en pièces
     * n'offre plus de double tirage, exactement comme elle ne bloque plus la
     * vue ni le passage (`detruire()`).
     */
    public function salleContientType(Carte $carte, int $salle, string $nom): bool
    {
        $entrees = (array) ($carte->grille['mobilier'] ?? []);

        if ($entrees === []) {
            return false;
        }

        $idsDuType = Mobilier::query()->where('nom', $nom)->pluck('id')->all();

        if ($idsDuType === []) {
            return false;
        }

        foreach ($entrees as $entree) {
            if ((int) ($entree['salle'] ?? -1) === $salle
                && in_array((int) ($entree['mobilier_id'] ?? 0), $idsDuType, true)
                && ! self::estDetruite($entree)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Meubles ATTAQUABLES AU COMBAT (PV + défense, 2026-10-04) — la TROISIÈME
     * voie de destruction, après la fouille et le jet de Body : un meuble
     * qu'on frappe comme un monstre jusqu'à épuiser ses PV (Crystal Cluster de
     * *Jungles of Delthrak*, Haut Autel et Coffres du Dread de *Wizards of
     * Morcar* — toutes sourcées « attacked in the normal way »/« as a
     * monster »).
     *
     * ⚠ PAS de garde « une tentative par héros » ici, à la différence de
     * `destructiblesAdjacents()` : un monstre se refrappe sans limite tant
     * qu'il tient debout, et c'est exactement ce que ces sources décrivent —
     * un coup qui ne suffit pas laisse le meuble ENTAMÉ, pas fermé à qui vient
     * de frapper.
     *
     * @return list<array{index: int, entree: array<string, mixed>, nom: string, type: Mobilier}>
     */
    public function attaquablesAdjacents(Carte $carte, int $x, int $y): array
    {
        $entrees = (array) ($carte->grille['mobilier'] ?? []);

        if ($entrees === []) {
            return [];
        }

        $catalogue = Mobilier::query()
            ->whereIn('id', collect($entrees)->pluck('mobilier_id')->filter()->unique())
            ->whereNotNull('pv_body')
            ->get(['id', 'nom', 'pv_body', 'defense_dice', 'effet'])
            ->keyBy('id');

        $trouves = [];

        foreach ($entrees as $index => $entree) {
            $type = $catalogue[$entree['mobilier_id'] ?? 0] ?? null;

            if ($type === null || self::estDetruite($entree) || MoteurEmbuscade::estFauxMeuble($entree)) {
                continue;
            }

            if ($this->adjacentAEmprise($entree, $x, $y, $carte)) {
                $trouves[] = [
                    'index' => (int) $index,
                    'entree' => $entree,
                    'nom' => (string) $type->nom,
                    'type' => $type,
                ];
            }
        }

        return $trouves;
    }

    /**
     * Meubles DÉTRUITS PAR UNE ACTION, sans jet (`effet.detruit_par_action`,
     * vocabulaire `MotsClesMobilier`) — le COCON de *Jungles of Delthrak* :
     * « A hero adjacent to a cocoon can spend an action to destroy it, which
     * removes the obstacle from board » (livret F9907 p. 4).
     *
     * ⚠ Une QUATRIÈME voie de destruction, distincte des trois autres, et c'est
     * le point : ni la fouille (rien à ouvrir), ni le jet de Body
     * (`destructiblesAdjacents()`, une tentative par héros), ni le combat
     * (`attaquablesAdjacents()`, PV et défense). Pas de garde « une tentative
     * par héros » ici : il n'y a pas de tentative qui échoue, l'action dépensée
     * EST la destruction.
     *
     * @return list<array{index: int, entree: array<string, mixed>, nom: string, type: Mobilier}>
     */
    public function detruisiblesParActionAdjacents(Carte $carte, int $x, int $y): array
    {
        $entrees = (array) ($carte->grille['mobilier'] ?? []);

        if ($entrees === []) {
            return [];
        }

        $catalogue = Mobilier::query()
            ->whereIn('id', collect($entrees)->pluck('mobilier_id')->filter()->unique())
            ->get(['id', 'nom', 'effet'])
            ->filter(fn (Mobilier $m) => MotsClesMobilier::detruitParAction((array) $m->effet))
            ->keyBy('id');

        $trouves = [];

        foreach ($entrees as $index => $entree) {
            $type = $catalogue[$entree['mobilier_id'] ?? 0] ?? null;

            if ($type === null || self::estDetruite($entree) || MoteurEmbuscade::estFauxMeuble($entree)) {
                continue;
            }

            if ($this->adjacentAEmprise($entree, $x, $y, $carte)) {
                $trouves[] = [
                    'index' => (int) $index,
                    'entree' => $entree,
                    'nom' => (string) $type->nom,
                    'type' => $type,
                ];
            }
        }

        return $trouves;
    }

    /**
     * SALLE DANGEREUSE — LECTEUR de `mobiliers.effet.salle_dangereuse` (`MotsClesMobilier::VOCABULAIRE`) : les meubles
     * ACTIFS de la salle `$salle` qui frappent au moment `$moment` (`fin_deplacement` pour la forge des nains,
     * `fin_tour` pour la fournaise). Actif = posé, non détruit, non désarmé.
     *
     * Un meuble désarmé ne frappe plus, mais il reste sur la carte : c'est un état DURABLE de la grille (`desarme`,
     * écrit par `desarmer()`), jamais un cache. Les monstres ne passent pas par ici : `ResolveurTour` ne l'appelle
     * que pour un HÉROS.
     *
     * @return list<array{index: int, entree: array<string, mixed>, nom: string, params: array{moment: string, exempte: ?string, desamorcable: bool}}>
     */
    public function salleDangereuseDe(Carte $carte, int $salle, string $moment): array
    {
        return array_values(array_filter(
            $this->dangersDeLaCarte($carte),
            fn (array $danger) => (int) ($danger['entree']['salle'] ?? -1) === $salle
                && $danger['params']['moment'] === $moment
                && $this->frappe($danger['entree']),
        ));
    }

    /**
     * Les meubles à salle dangereuse ACTIFS dont l'emprise touche la case (x, y) — ceux qu'un héros adjacent peut
     * désamorcer (`MenuMoteur`, la même couture que le piège). Le contact est orthogonal, comme partout
     * (`Grille::sontAdjacentes()`, via `adjacentAEmprise()`).
     *
     * @return list<array{index: int, entree: array<string, mixed>, nom: string, params: array{moment: string, exempte: ?string, desamorcable: bool}}>
     */
    public function salleDangereuseAdjacentes(Carte $carte, int $x, int $y): array
    {
        return array_values(array_filter(
            $this->dangersDeLaCarte($carte),
            fn (array $danger) => $this->frappe($danger['entree']) && $this->adjacentAEmprise($danger['entree'], $x, $y, $carte),
        ));
    }

    /**
     * Le meuble à salle dangereuse ACTIF dont l'ancre est exactement la case (x, y), ou `null`. C'est la vérification
     * de l'option de désamorçage au résolveur : l'option ne porte que l'ancre, jamais un index de tableau.
     *
     * @return array{index: int, entree: array<string, mixed>, nom: string, params: array{moment: string, exempte: ?string, desamorcable: bool}}|null
     */
    public function salleDangereuseEn(Carte $carte, int $x, int $y): ?array
    {
        foreach ($this->dangersDeLaCarte($carte) as $danger) {
            if ((int) $danger['entree']['x'] === $x && (int) $danger['entree']['y'] === $y && $this->frappe($danger['entree'])) {
                return $danger;
            }
        }

        return null;
    }

    /**
     * La classe épargnée par une salle dangereuse : « except the dwarf » (forge) ; `null` n'épargne personne (fournaise).
     * Le seul point de passage de cette question.
     *
     * @param  array{moment: string, exempte: ?string, desamorcable: bool}  $params
     */
    public static function heroEpargne(array $params, Personnage $heros): bool
    {
        return $params['exempte'] !== null && $heros->classe === $params['exempte'];
    }

    /**
     * Écrit le désarmement d'une salle dangereuse, durablement : la carte (une colonne JSON) porte `desarme`.
     */
    public function desarmer(Carte $carte, int $index): void
    {
        $grille = $carte->grille;

        if (! isset($grille['mobilier'][$index])) {
            return;
        }

        $grille['mobilier'][$index]['desarme'] = true;

        $carte->update(['grille' => $grille]);
    }

    /** Un meuble frappe-t-il encore ? Ni détruit, ni désarmé. */
    private function frappe(array $entree): bool
    {
        return ! self::estDetruite($entree) && empty($entree['desarme']);
    }

    /**
     * Toutes les entrées de la carte dont le type porte une salle dangereuse, avec leurs paramètres normalisés.
     * Une seule lecture du catalogue par appel (pas une requête par meuble).
     *
     * @return array<int, array{index: int, entree: array<string, mixed>, nom: string, params: array{moment: string, exempte: ?string, desamorcable: bool}}>
     */
    private function dangersDeLaCarte(Carte $carte): array
    {
        $entrees = (array) ($carte->grille['mobilier'] ?? []);

        if ($entrees === []) {
            return [];
        }

        $catalogue = Mobilier::query()
            ->whereIn('id', collect($entrees)->pluck('mobilier_id')->filter()->unique())
            ->get(['id', 'nom', 'effet'])
            ->keyBy('id');

        $dangers = [];

        foreach ($entrees as $index => $entree) {
            $type = $catalogue[$entree['mobilier_id'] ?? 0] ?? null;
            $params = $type === null ? null : MotsClesMobilier::salleDangereuse((array) $type->effet);

            if ($params === null || MoteurEmbuscade::estFauxMeuble($entree)) {
                continue;
            }

            $dangers[(int) $index] = [
                'index' => (int) $index,
                'entree' => $entree,
                'nom' => (string) $type->nom,
                'params' => $params,
            ];
        }

        return $dangers;
    }

    /**
     * PV restants d'un meuble attaquable — initialisés aux PV du CATALOGUE
     * tant qu'aucun coup n'a encore été porté (`pv_restants` absent de
     * l'entrée). Même patron que `estDetruite()` : l'état de PARTIE vit dans
     * la grille, le catalogue reste la donnée de référence.
     *
     * @param  array<string, mixed>  $entree
     */
    public static function pvRestants(array $entree, Mobilier $type): int
    {
        return array_key_exists('pv_restants', $entree)
            ? (int) $entree['pv_restants']
            : (int) $type->pv_body;
    }

    /**
     * Rotation, en degrés (0 ou 90), du PICTOGRAMME d'un meuble posé : la décision du serveur, publiée telle quelle
     * (`symbole_rotation`), jamais re-dérivée côté client.
     *
     * L'image du livret dessine le meuble dans le sens de son CATALOGUE (`largeur`×`hauteur`). `AssembleurCarte` pose
     * une pièce couchée ou debout au hasard (`tenterPoseMobilier()`) : un râtelier 1×3 peut donc se trouver posé 3×1,
     * et son dessin resterait debout, hors de sa silhouette. On le tourne quand l'emprise POSÉE est la transposée de
     * celle du catalogue, et qu'elle n'est pas carrée — un carré se pose et se lit pareil dans les deux sens.
     */
    public static function rotationSymbole(int $l, int $h, Mobilier $type): int
    {
        $transposee = $l === (int) $type->hauteur && $h === (int) $type->largeur;

        return $transposee && $l !== $h ? 90 : 0;
    }

    /**
     * Inflige `$degats` au meuble d'index `$index`, et le détruit à 0 PV —
     * `detruire()` pose le MÊME drapeau `detruit` que le jet de Body, lu par
     * la boucle UNIQUE de `FabriqueGrille::pour()` : la pièce cesse de bloquer
     * mouvement ET vue d'un seul geste, quelle que soit la voie qui l'a
     * détruite.
     *
     * @return array{pv_restants: int, detruit: bool}
     */
    public function infligerDegats(Carte $carte, int $index, int $degats, ?Personnage $par = null): array
    {
        $grille = $carte->grille;
        $entree = $grille['mobilier'][$index] ?? null;

        if ($entree === null) {
            return ['pv_restants' => 0, 'detruit' => true];
        }

        $type = Mobilier::find((int) ($entree['mobilier_id'] ?? 0));
        $avant = $type === null ? 0 : self::pvRestants($entree, $type);
        $apres = max(0, $avant - max(0, $degats));

        $grille['mobilier'][$index]['pv_restants'] = $apres;

        if ($apres <= 0) {
            $grille['mobilier'][$index]['detruit'] = true;
        }

        $carte->update(['grille' => $grille]);

        if ($apres <= 0) {
            $this->signalerDestruction($carte, $index, $par);
        }

        return ['pv_restants' => $apres, 'detruit' => $apres <= 0];
    }

    /**
     * L'index du MUR MAGIQUE debout qui couvre la case (x, y), ou `null`.
     *
     * Lu par les sorts de Dread qui « rencontrent » un mur (*Lightning Strike*
     * et *Earthquake* : « If a Lightning Strike or Earthquake meets a magical
     * wall, both spells are cancelled », carton p. 10).
     */
    public function murMagiqueSur(Carte $carte, int $x, int $y): ?int
    {
        $entrees = (array) ($carte->grille['mobilier'] ?? []);

        if ($entrees === []) {
            return null;
        }

        $murs = Mobilier::query()
            ->whereIn('nom', self::MURS_MAGIQUES)
            ->pluck('id')
            ->all();

        foreach ($entrees as $index => $entree) {
            if (! in_array($entree['mobilier_id'] ?? 0, $murs, true) || self::estDetruite($entree)) {
                continue;
            }

            $ox = (int) $entree['x'];
            $oy = (int) $entree['y'];

            if ($x >= $ox && $x < $ox + (int) ($entree['l'] ?? 1) && $y >= $oy && $y < $oy + (int) ($entree['h'] ?? 1)) {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * Retire un mur magique de la carte, d'un coup, quels que soient ses PV —
     * « the pieces are removed from the board ». Le même drapeau `detruit` que
     * toutes les autres voies de destruction.
     */
    public function retirerMurMagique(Carte $carte, int $index): void
    {
        $entree = (array) ($carte->grille['mobilier'][$index] ?? []);
        $type = Mobilier::find((int) ($entree['mobilier_id'] ?? 0));

        if ($entree !== [] && $type !== null) {
            $this->infligerDegats($carte, $index, self::pvRestants($entree, $type));
        }
    }

    /**
     * POINT DE PASSAGE UNIQUE pour poser un mur magique EN COURS DE QUÊTE —
     * Wall of Stone (sort de héros, Spells of Protection, 2026-10-06)
     * aujourd'hui ; Wall of Ice (Storm Master) et Wall of Flame (High Mage)
     * s'y brancheront à la vague 2 des sorts de Sorcier du Dread, comme
     * nommé dans le brief. DEUX cases (décision de René, 2026-10-05 — « covers
     * 2 squares not occupied by figures » ; le « une case » du 2026-10-04 est
     * annulé) : bâti sur le mobilier ATTAQUABLE déjà construit
     * (`attaquablesAdjacents()`/`pvRestants()`/`infligerDegats()`, chantier
     * 2026-10-04), donc AUCUN nouveau lecteur de combat — seule la POSE est
     * neuve, et elle tient en une entrée `l`/`h` de deux cases.
     *
     * Ajoute une entrée à `carte.grille['mobilier']`, la MÊME boucle que
     * `FabriqueGrille::pour()` parcourt déjà pour TOUT le mobilier : bloquer
     * le mouvement ET la vue (contrairement au Haut Autel/Coffre du Dread,
     * `bloque_vue: false` — un mur, lui, REMPLACE la roche, voir
     * `MobilierSeeder`) est donc acquis SANS code supplémentaire.
     *
     * ⚠ Aucune case de SALLE n'est requise : un couloir est une cible
     * légitime (sceller un corridor est l'usage tactique le plus évident du
     * sort) — `salle` reste `null` dans ce cas, et c'est
     * `EtatGroupe::mobilier()` qui sait désormais publier un meuble SANS
     * salle via le brouillard de LA CASE, même correctif que les leviers de
     * couloir (2026-09-11).
     *
     * ⚠ AUCUN contrôle de connexité ici, à dessein : c'est un choix TACTIQUE
     * du joueur en train de jouer, pas un placement procédural à la
     * génération — la pièce de carton se pose où le joueur la pose, pour le
     * meilleur et pour le pire, exactement comme au plateau.
     *
     * @return array{index: int, nom: string, pv_body: ?int, defense_dice: ?int} la nouvelle entrée, pour le payload
     */
    public function poserMurMagique(Carte $carte, array $cases, string $nomMur): array
    {
        $type = Mobilier::where('nom', $nomMur)->first();

        if ($type === null) {
            throw new RuntimeException("Mur magique inconnu au catalogue : « {$nomMur} ».");
        }

        // Une PAIRE de cases orthogonalement contiguës (`MoteurSorts::entreesPoseMurMagique()`
        // fournit la liste légale ; le résolveur ne pose que ce que le menu a
        // offert). Une seule entrée de mobilier couvre les deux : un PV perdu
        // détruit donc tout le mur d'un coup, et `FabriqueGrille` le bloque
        // par `l`/`h` comme n'importe quel meuble de deux cases.
        if (count($cases) !== 2) {
            throw new RuntimeException('Un mur magique couvre exactement deux cases.');
        }

        [$a, $b] = [$cases[0], $cases[1]];

        if (! Grille::sontAdjacentes((int) $a['x'], (int) $a['y'], (int) $b['x'], (int) $b['y'], carte: $carte)) {
            throw new RuntimeException('Les deux cases d\'un mur magique doivent être orthogonalement contiguës.');
        }

        $x = min($a['x'], $b['x']);
        $y = min($a['y'], $b['y']);
        $l = abs($a['x'] - $b['x']) + 1;
        $h = abs($a['y'] - $b['y']) + 1;

        $grille = $carte->grille;
        $mobiliers = (array) ($grille['mobilier'] ?? []);
        $salles = (array) data_get($grille, 'salles', []);

        $mobiliers[] = [
            'mobilier_id' => $type->id,
            'x' => $x,
            'y' => $y,
            'l' => $l,
            'h' => $h,
            // La salle de la case ORIGINE : `EtatGroupe::mobilier()` publie le
            // meuble par la salle qu'il porte — un mur à cheval sur deux salles
            // suit la première, nommé plutôt que deviné.
            'salle' => Salles::indexDe($salles, $x, $y),
        ];

        $grille['mobilier'] = $mobiliers;
        $carte->update(['grille' => $grille]);

        return [
            'index' => array_key_last($mobiliers),
            'nom' => $type->nom,
            'pv_body' => $type->pv_body,
            'defense_dice' => $type->defense_dice,
        ];
    }

    private function adjacentAEmprise(array $entree, int $x, int $y, Carte $carte): bool
    {
        $ox = (int) $entree['x'];
        $oy = (int) $entree['y'];

        for ($dx = 0; $dx < (int) ($entree['l'] ?? 1); $dx++) {
            for ($dy = 0; $dy < (int) ($entree['h'] ?? 1); $dy++) {
                // `diagonale` : un texte qui la NOMME — le coffre du tournoi se fouille « adjacent or diagonal »
                // (F9528 p. 13). Ailleurs, le contact reste orthogonal.
                if (Grille::sontAdjacentes($ox + $dx, $oy + $dy, $x, $y, (bool) ($entree['diagonale'] ?? false), carte: $carte)) {
                    return true;
                }
            }
        }

        return false;
    }
}
