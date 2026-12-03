<?php

declare(strict_types=1);

namespace App\Partie\Classique;

use App\Engine\MotsClesQuete;
use App\Events\NarrationDiffusee;
use App\Models\InstanceMonstre;
use App\Partie\Salles;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Bourses;
use App\Partie\CaseLibre;
use App\Partie\FabriqueGrille;
use App\Partie\MoteurDegats;
use App\Partie\MoteurMobilier;
use App\Partie\MoteurPieges;
use App\Partie\MoteurPortes;
use App\Partie\RangementObjet;
use App\Partie\ResolveurTour;
use App\Partie\TamponAnnonces;
use App\Support\Journal;
use LogicException;

/**
 * LES NOTES D'UNE QUÊTE CONSTRUITE — le point de passage UNIQUE de « quand → alors »
 * (`docs/plan-mode-classique.md` §4, lot K3 ; vocabulaire fermé : `App\Engine\MotsClesQuete`).
 *
 * Les coutures du moteur ne lisent jamais une note : elles SIGNALENT ce qui vient de se produire
 * ({@see signaler()}) — une salle fouillée, une case foulée, une porte ouverte, une figure tombée. Ce lecteur, et lui
 * seul, retrouve les notes concernées, vérifie leurs conditions, les marque jouées, applique chaque effet par le
 * moteur qui le résout déjà (`Bourses`, `RangementObjet`, `MoteurDegats`…) et l'ANNONCE : un effet automatique que rien
 * n'annonce est injouable.
 *
 * Tout ce qu'il lit est FIGÉ sur la quête au départ (`quetes.document_construit`), tout ce qu'il écrit est une colonne
 * (`quetes.notes_jouees`, `quetes.drapeaux`). Rien en cache. Une quête générée n'a pas de notes : sans effet.
 *
 * Décisions écrites :
 * - **une fois** par défaut (`une_fois: true`) : la note marquée jouée ne tire plus. Elle est marquée AVANT ses
 *   effets — un effet qui re-signale (une apparition tuée sur-le-champ) ne la fait pas boucler.
 * - **la fouille** : une salle dont une note tire sur CETTE fouille rend ce que la note dit, et ne pioche pas de carte
 *   de trésor (LR p. 14 : la carte se tire « sans trésor spécial prévu par le livret »). Une fois le trésor spécial
 *   pris, la salle n'en a plus : les fouilles suivantes piochent comme partout. Le livret ne tranche pas ce second
 *   cas ; l'auteur qui veut que chaque héros trouve le sien écrit `une_fois: false`.
 * - **le héros qui déclenche** reçoit l'or et l'objet, subit les dégâts. Une figure qui tombe sans qu'un héros ne
 *   l'ait achevée (un piège) n'a pas de déclencheur : l'or est alors partagé (`Bourses::verser()` sans bénéficiaire),
 *   l'objet va au premier héros dans l'ordre du tour, les dégâts ne touchent personne.
 * - **une apparition** se pose sur la case écrite ; si elle est prise, sur la plus proche (`CaseLibre`).
 */
final class NotesDeQuete
{
    public function __construct(private readonly CatalogueConstructeur $catalogue) {}

    /**
     * Quelque chose vient de se produire : joue les notes que cela déclenche, dans l'ordre où l'auteur les a écrites.
     *
     * @param  string  $declencheur  une clé de `MotsClesQuete::DECLENCHEURS`
     * @param  array<string, mixed>  $contexte  ce qui s'est produit, dans les termes des cibles : `salle` (index de
     *                                          salle du moteur), `case` (`{x, y}`), `porte` (index), `monstre` (index)
     * @return list<array<string, mixed>> les notes jouées, telles qu'annoncées
     */
    public function signaler(Quete $quete, string $declencheur, array $contexte, ?Personnage $heros = null): array
    {
        if (! isset(MotsClesQuete::DECLENCHEURS[$declencheur])) {
            throw new LogicException("Déclencheur de note inconnu : « {$declencheur} » (voir MotsClesQuete::DECLENCHEURS).");
        }

        if (! $quete->estConstruite()) {
            return [];
        }

        $jouees = [];

        foreach ((array) ($quete->documentConstruit()['notes'] ?? []) as $index => $note) {
            if (data_get($note, 'quand.declencheur') !== $declencheur
                || ! $this->cibleAtteinte($quete, (array) data_get($note, 'quand.cible', []), $contexte)) {
                continue;
            }

            // PAR HÉROS (lot E4 suite) : une note `par_heros` ne se marque jamais pour la quête, seulement pour le héros qui l'a jouée.
            $parHeros = ! empty($note['par_heros']);
            $uneFois = ! $parHeros && (bool) ($note['une_fois'] ?? true);

            if ($this->dejaJouee($quete, $index, (array) $note, $heros)) {
                continue;
            }

            if (! $this->conditionRemplie($quete, (array) $note, $heros)) {
                continue;
            }

            // GLISSADE BLOQUÉE (lot E4) : un meuble que sa case d'arrivée empêche de glisser ne laisse rien se jouer — la note
            // ne se consomme pas (elle reste armée pour la prochaine fouille) et le fil dit pourquoi. `attend()` tient la
            // fouille « répondue » par la note, pour que la porte ne se révèle pas en contournant le meuble.
            if (($bloque = $this->glissadeBloquee($quete, (array) $note)) !== null) {
                $jouees[] = $this->annonceGlissadeBloquee($quete, (array) $note, $declencheur, $heros, $bloque);

                continue;
            }

            if ($uneFois) {
                $quete->update(['notes_jouees' => [...(array) $quete->relire('notes_jouees')->notes_jouees, $index]]);
            }
            if ($parHeros) {
                $this->marquerPourHeros($quete, $index, $heros);
            }

            $jouees[] = $this->jouer($quete, (array) $note, $declencheur, $heros);
        }

        return $jouees;
    }

    /**
     * Une note tirerait-elle sur cet événement ? Lecture seule — pour décider AVANT d'agir (la fouille choisit entre la
     * note et la carte de trésor) sans rien marquer.
     *
     * @param  array<string, mixed>  $contexte
     */
    public function attend(Quete $quete, string $declencheur, array $contexte, ?Personnage $heros = null): bool
    {
        if (! $quete->estConstruite()) {
            return false;
        }

        foreach ((array) ($quete->documentConstruit()['notes'] ?? []) as $index => $note) {
            if (data_get($note, 'quand.declencheur') !== $declencheur
                || ! $this->cibleAtteinte($quete, (array) data_get($note, 'quand.cible', []), $contexte)) {
                continue;
            }

            if ($this->dejaJouee($quete, (int) $index, (array) $note, $heros)) {
                continue;
            }

            if ($this->conditionRemplie($quete, (array) $note, $heros)) {
                return true;
            }
        }

        return false;
    }

    /**
     * La note est-elle DÉJÀ jouée ? Pour la quête (`une_fois`, `quetes.notes_jouees`), ou pour CE héros (`par_heros`, lot E4
     * suite : `quetes.drapeaux._notes_par_heros[rang]`). Une note « par héros » sans héros qui déclenche ne se joue pas.
     *
     * @param  array<string, mixed>  $note
     */
    private function dejaJouee(Quete $quete, int $index, array $note, ?Personnage $heros): bool
    {
        if (! empty($note['par_heros'])) {
            return $heros === null || in_array((int) $heros->id, $this->herosDeLaNote($quete, $index), true);
        }

        return (bool) ($note['une_fois'] ?? true) && in_array($index, (array) $quete->relire('notes_jouees')->notes_jouees, true);
    }

    /** Les héros qui ont déjà joué la note `$index` (`par_heros`), lus en base. @return list<int> */
    private function herosDeLaNote(Quete $quete, int $index): array
    {
        return array_map('intval', (array) data_get($quete->relire('drapeaux')->drapeaux, '_notes_par_heros.'.$index, []));
    }

    /** Note le héros comme servi par la note `$index` : le souvenir dure la quête, en base (`quetes.drapeaux`). */
    private function marquerPourHeros(Quete $quete, int $index, ?Personnage $heros): void
    {
        if ($heros === null || in_array((int) $heros->id, $this->herosDeLaNote($quete, $index), true)) {
            return;
        }
        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        $drapeaux['_notes_par_heros'][$index] = [...$this->herosDeLaNote($quete, $index), (int) $heros->id];
        $quete->update(['drapeaux' => $drapeaux]);
    }

    /**
     * La condition d'une note — UN seul endroit, lu par `signaler()` et `attend()` : `si_drapeau` (le drapeau est posé) et,
     * depuis le lot K6, `sauf_drapeau` (il ne l'est PAS — la fouille du trésor d'un autel dont le glyphe n'a pas été
     * détruit). `Quete::aDrapeau()` les lit, quête puis campagne.
     */
    private function conditionRemplie(Quete $quete, array $note, ?Personnage $heros = null): bool
    {
        $si = data_get($note, 'quand.si_drapeau');
        $sauf = data_get($note, 'quand.sauf_drapeau');
        // DÉGUISEMENT (lot K6, *Dread Moon*) : `si_deguise` — le héros qui déclenche est (true) ou n'est pas (false)
        // déguisé : « the Thief steals 25 gold unless that hero is disguised », le bloc qui tombe sous un héros à découvert.
        $deguise = data_get($note, 'quand.si_deguise');
        $estDeguise = $heros !== null && (bool) ($quete->etatsPersonnages()->where('personnage_id', $heros->id)->value('deguise') ?? false);

        // PORTEUR (lot E1, E4) : `si_porte` — le héros qui déclenche a cet objet dans son sac ou en main ; `sauf_porte` — il ne
        // l'a PAS (Dread Moon q. 7 C : « If a hero opens it without wearing a Lunar Charm »). Sans héros qui déclenche, aucune des
        // deux ne tient : rien à porter. Un seul lecteur, `PorteurObjet::porte()`.
        $porte = data_get($note, 'quand.si_porte');
        if ($porte !== null && ! PorteurObjet::porte($heros, is_array($porte) ? array_map('strval', $porte) : (string) $porte)) {
            return false;
        }
        $saufPorte = data_get($note, 'quand.sauf_porte');
        if ($saufPorte !== null && ($heros === null || PorteurObjet::porte($heros, (string) $saufPorte))) {
            return false;
        }

        // SALLE SANS MONSTRE (lot E2, *Against the Ogre Horde* q. 5 C : « be the sole occupants of the room for one hero's
        // full turn ») : `si_sans_monstre: id de salle` — aucune figure active n'y est.
        $sansMonstre = data_get($note, 'quand.si_sans_monstre');
        if (is_string($sansMonstre) && ! $this->salleSansMonstre($quete, $sansMonstre)) {
            return false;
        }

        // ESCORTE (lot E4 suite, *Mage of the Mirror* F7539 p. 12 : « If the prospector is with the heroes… ») : `si_escorte` —
        // le captif escorté de ce slug est PORTÉ par un héros du groupe, où qu'il soit.
        $escorte = data_get($note, 'quand.si_escorte');
        if ($escorte !== null && ! app(Escorte::class)->porte($quete, (string) $escorte)) {
            return false;
        }

        return ($si === null || $quete->aDrapeau((string) $si))
            && ($sauf === null || ! $quete->aDrapeau((string) $sauf))
            && ($deguise === null || ($heros !== null && $estDeguise === (bool) $deguise));
    }

    /** Aucune figure active (révélée ou non) ne se tient dans la salle d'id `$id`. */
    private function salleSansMonstre(Quete $quete, string $id): bool
    {
        $salles = (array) ($quete->carte?->grille['salles'] ?? []);

        return ! $quete->instancesMonstres()->where('etat', 'actif')->whereNotNull('position_x')->get()
            ->contains(fn (InstanceMonstre $m) => ($i = Salles::indexDe($salles, (int) $m->position_x, (int) $m->position_y)) !== null
                && Salles::designe((array) ($salles[$i] ?? []), $id));
    }

    /** Le rang d'une figure parmi les monstres POSÉS par l'auteur (`quete.monstres`), ou `null` si elle n'en est pas. */
    public function rangDuMonstre(Quete $quete, InstanceMonstre $instance): ?int
    {
        if (! $quete->estConstruite()) {
            return null;
        }
        $rang = self::figuresPosees($quete)->pluck('id')->search($instance->id);

        return $rang === false ? null : (int) $rang;
    }

    /**
     * Les figures POSÉES PAR L'AUTEUR, dans l'ordre de `quete.monstres` — point de passage unique de « l'index d'un monstre
     * posé » (notes `mort` / `morts`, `retirer`, `eveiller`). Elles sont créées les premières, dans l'ordre du document, en
     * une transaction (`DemarreurQueteConstruite`) : les N plus petits identifiants de la quête ; un errant, une apparition,
     * une invocation naissent après. QUÊTE À ÉTAGES (lot E2) : à partir du premier identifiant de l'étage courant
     * (`Classique\Etages`), dont les monstres ont remplacé ceux de la quête dans son document.
     *
     * @return \Illuminate\Support\Collection<int, InstanceMonstre>
     */
    public static function figuresPosees(Quete $quete): \Illuminate\Support\Collection
    {
        $poses = count((array) ($quete->documentConstruit()['monstres'] ?? []));

        return $quete->instancesMonstres()->where('id', '>=', Etages::premierIdentifiant($quete))
            ->orderBy('id')->limit($poses)->get()->values();
    }

    /**
     * La cible écrite par l'auteur est-elle celle de l'événement ? Une cible n'a qu'UNE clé (la validation l'impose).
     *
     * @param  array<string, mixed>  $cible
     * @param  array<string, mixed>  $contexte
     */
    private function cibleAtteinte(Quete $quete, array $cible, array $contexte): bool
    {
        if (array_key_exists('salle', $cible)) {
            $index = $contexte['salle'] ?? null;

            // L'`id` de l'auteur est porté par la salle de la carte (`CarteConstruite`) : le moteur, lui, compte en index.
            return $index !== null
                && Salles::designe((array) data_get($quete->carte?->grille, "salles.{$index}", []), (string) $cible['salle']);
        }

        if (array_key_exists('case', $cible)) {
            return isset($contexte['case'])
                && (int) data_get($cible, 'case.x') === (int) $contexte['case']['x']
                && (int) data_get($cible, 'case.y') === (int) $contexte['case']['y'];
        }

        // Lot E2 : l'une des cases de la liste (« any of these corridors », F9528 q. 6 B).
        if (array_key_exists('cases', $cible)) {
            return isset($contexte['case']) && collect((array) $cible['cases'])->contains(
                fn ($c) => (int) data_get($c, 'x') === (int) $contexte['case']['x'] && (int) data_get($c, 'y') === (int) $contexte['case']['y']);
        }

        // D5 (lot K5a) : le N-ième tour du MJ, ou n'importe lequel après lui — `une_fois` dit s'il tire une fois ou à chaque.
        if (array_key_exists('tour', $cible)) {
            return isset($contexte['tour']) && (int) $contexte['tour'] >= (int) $cible['tour'];
        }

        // Lot E1 : TOUTES les figures désignées sont tombées — celle qui vient de tomber en est, et les autres aussi.
        if (array_key_exists('monstres', $cible)) {
            $liste = array_map('intval', (array) $cible['monstres']);
            if (! isset($contexte['monstre']) || ! in_array((int) $contexte['monstre'], $liste, true)) {
                return false;
            }
            $poses = self::figuresPosees($quete);

            return collect($liste)->every(fn (int $i) => ($poses[$i] ?? null)?->etat !== 'actif');
        }

        // Lot E2 : l'objet jeté dans le réceptacle, nommé par son slug du catalogue.
        if (array_key_exists('objet', $cible)) {
            return isset($contexte['objet']) && (string) $cible['objet'] === (string) $contexte['objet'];
        }

        // Lot E2 (G0052 q. 10 G) : chaque héros debout à une porte, toutes différentes, toutes parmi celles désignées.
        if (array_key_exists('portes', $cible)) {
            $occupees = (array) ($contexte['portes'] ?? []);
            $designees = array_map('intval', (array) $cible['portes']);

            return $occupees !== [] && ! in_array(null, $occupees, true)
                && count(array_unique($occupees)) === count($occupees)
                && array_diff($occupees, $designees) === [];
        }

        // Lot E1 : le captif libéré, nommé par le slug de sa fiche de mercenaire.
        if (array_key_exists('captif', $cible)) {
            return isset($contexte['captif']) && (string) $cible['captif'] === (string) $contexte['captif'];
        }

        foreach (['porte', 'monstre', 'mobilier'] as $cle) {
            if (array_key_exists($cle, $cible)) {
                return isset($contexte[$cle]) && (int) $cible[$cle] === (int) $contexte[$cle];
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $note
     * @return array<string, mixed>
     */
    /** Le repère de la note en train de se jouer — lu par `effetOffre()`, qui garde la trace de qui l'a déclarée. */
    private string $repereEnCours = '';

    /** Vrai pendant qu'une frame qui ouvre une porte se joue : ses textes attendent la fin de la frame (`direLesTextes()`). */
    private bool $differerTextes = false;

    private function jouer(Quete $quete, array $note, string $declencheur, ?Personnage $heros): array
    {
        $this->repereEnCours = (string) ($note['repere'] ?? '');

        // REMARQUE 6, SUITE (lot E4, 2026-12-03) : une note qui ouvre ou révèle une porte ne lit son texte qu'À LA FIN, quand on
        // sait si la porte a bougé. Les autres notes lisent leur texte sur le champ, comme avant. Une note se joue dans une
        // note (`signaler()` en cascade) : le drapeau est sauvegardé et rendu, pour ne jamais changer celui de la note externe.
        $alors = (array) ($note['alors'] ?? []);
        $differer = MotsClesQuete::frameOuvreUnePorte($alors);
        $precedent = $this->differerTextes;
        $this->differerTextes = $differer;
        try {
            $effets = $this->jouerSousEffets($quete, $alors, $heros);
        } finally {
            $this->differerTextes = $precedent;
        }

        if ($differer) {
            $effets = $this->direLesTextes($quete, $effets);
        }

        $payload = [
            'type' => 'note_de_quete',
            'repere' => (string) ($note['repere'] ?? ''),
            'declencheur' => $declencheur,
            'personnage' => $heros?->nom,
            'effets' => $effets,
        ];

        app(TamponAnnonces::class)->annoncer(
            $quete->groupe,
            $payload,
            $heros === null ? null : ['type' => 'personnage', 'id' => $heros->id, 'nom' => $heros->nom],
        );

        return $payload;
    }

    // ─── Les effets : un lecteur par mot de `MotsClesQuete::EFFETS` ───────────────────────────────────────────────

    /**
     * E1 — le texte est lu à la table (le bandeau du maître du jeu), et gardé au journal. Dans une frame qui ouvre une porte,
     * il attend la fin de la frame (`direLesTextes()`) : le résultat garde le texte et sa variante `si_deja`.
     */
    private function effetTexte(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $texte = trim((string) ($effet['texte'] ?? ''));

        if ($this->differerTextes) {
            return ['texte' => $texte, ...(isset($effet['si_deja']) ? ['si_deja' => trim((string) $effet['si_deja'])] : [])];
        }

        $this->dire($quete, $texte);

        return ['texte' => $texte];
    }

    /** Lit un texte à la table et au journal. Un texte vide ne se lit pas. */
    private function dire(Quete $quete, string $texte): void
    {
        if ($texte === '') {
            return;
        }

        $evenement = Journal::ajouter($quete->groupe, 'narration', ['texte' => $texte]);
        broadcast(new NarrationDiffusee($quete->groupe, $texte, queteId: $quete->id, sequence: $evenement->sequence));
    }

    /**
     * LE TEXTE D'UNE NOTE QUI OUVRE OU RÉVÈLE UNE PORTE, décidé après ses effets (lot E4, remarque 6, suite, 2026-12-03). Si TOUTES
     * les portes jouées n'ont rien changé (`ouverte` / `revelee` faux : « deja »), chaque texte se remplace par son `si_deja`,
     * ou se tait s'il n'en a pas — le fil garde alors la phrase du moteur. Une porte qui a bougé garde le texte d'auteur.
     * Les textes se lisent dans l'ordre de la frame. Rend les effets, texte réécrit.
     *
     * @param  list<array<string, mixed>>  $effets
     * @return list<array<string, mixed>>
     */
    private function direLesTextes(Quete $quete, array $effets): array
    {
        $portes = array_values(array_filter(
            MotsClesQuete::effetsDeFrame($effets),
            fn (array $effet) => in_array($effet['effet'], MotsClesQuete::EFFETS_DE_PORTE, true),
        ));
        $sansEffet = $portes !== [] && array_reduce(
            $portes,
            fn (bool $tout, array $porte) => $tout && (($porte['ouverte'] ?? $porte['revelee'] ?? true) === false),
            true,
        );

        return self::reecrireTextes($effets, function (array $texte) use ($quete, $sansEffet): array {
            $siDeja = $texte['si_deja'] ?? null;
            unset($texte['si_deja']);

            $texte['texte'] = $sansEffet ? (string) ($siDeja ?? '') : (string) ($texte['texte'] ?? '');
            $this->dire($quete, $texte['texte']);

            return $texte;
        });
    }

    /**
     * Réécrit, dans l'ordre, chaque effet `texte` d'une frame (à toute profondeur, `effets` imbriqués compris), sans entrer dans
     * une offre : sa frame à elle.
     *
     * @param  list<array<string, mixed>>  $effets
     * @param  callable(array<string, mixed>): array<string, mixed>  $ecrire
     * @return list<array<string, mixed>>
     */
    private static function reecrireTextes(array $effets, callable $ecrire): array
    {
        return array_map(function (array $effet) use ($ecrire): array {
            if (($effet['effet'] ?? null) === MotsClesQuete::OFFRE) {
                return $effet;
            }
            if (($effet['effet'] ?? null) === MotsClesQuete::TEXTE) {
                return $ecrire($effet);
            }
            if (isset($effet['effets']) && is_array($effet['effets'])) {
                $effet['effets'] = self::reecrireTextes($effet['effets'], $ecrire);
            }

            return $effet;
        }, $effets);
    }

    /** E2 — l'or va à la bourse du héros qui déclenche (`Bourses`) ; sans lui, il est partagé. */
    /**
     * Joue une liste d'effets hors d'une note qui se déclenche — ceux d'une OFFRE acceptée (`Reputation::accepter()`) —, par
     * les mêmes lecteurs, annoncés comme une note sous le même repère. Rend le résultat (`note_de_quete`).
     *
     * @param  list<array<string, mixed>>  $effets
     * @return array<string, mixed>
     */
    public function jouerEffets(Quete $quete, array $effets, string $repere, ?Personnage $heros, string $declencheur = 'offre'): array
    {
        return $this->jouer($quete, ['repere' => $repere, 'alors' => $effets], $declencheur, $heros);
    }

    /**
     * Joue une liste d'effets — ceux d'une note, et les effets IMBRIQUÉS d'un effet composé (`jet`, `sinon`), rendus dans
     * le résultat de leur parent : le fil les dit sous lui (`LignesEffetsAutomatiques::noteDeQuete()`). Un seul endroit
     * lit `MotsClesQuete::EFFETS[…]['lecteur']`.
     *
     * @param  list<array<string, mixed>>  $effets
     * @return list<array<string, mixed>>
     */
    private function jouerSousEffets(Quete $quete, array $effets, ?Personnage $heros): array
    {
        $resultats = [];
        foreach ($effets as $effet) {
            $nom = (string) ($effet['effet'] ?? '');
            $lecteur = MotsClesQuete::EFFETS[$nom]['lecteur']
                ?? throw new LogicException("Effet de note inconnu : « {$nom} » (voir MotsClesQuete::EFFETS).");
            $resultats[] = ['effet' => $nom, ...$this->{$lecteur}($quete, (array) $effet, $heros)];
        }

        return $resultats;
    }

    /**
     * Lot E1 — UN JET DE DÉS ROUGES, dont l'issue choisit les effets (« roll one red die: on 1-2 … on 3-6 … »). Les dés
     * viennent du lanceur injectable (`LanceurDes`) ; une issue non couverte ne joue rien, et le fil le dit.
     */
    private function effetJet(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $des = app(\App\Engine\Des\LanceurDes::class);
        $faces = [];
        for ($i = 0; $i < max(1, min(2, (int) ($effet['des'] ?? 1))); $i++) {
            $faces[] = $des->d6();
        }
        $total = array_sum($faces);
        foreach ((array) ($effet['issues'] ?? []) as $k => $issue) {
            if ($total >= (int) ($issue['de'] ?? 0) && $total <= (int) ($issue['a'] ?? 0)) {
                return ['faces' => $faces, 'total' => $total, 'issue' => $k,
                    'plage' => [(int) $issue['de'], (int) $issue['a']],
                    'effets' => $this->jouerSousEffets($quete, (array) ($issue['alors'] ?? []), $heros)];
            }
        }

        return ['faces' => $faces, 'total' => $total, 'issue' => null, 'effets' => []];
    }

    /**
     * Lot E1 — un objet TIRÉ AU HASARD dans la liste de l'auteur (« draws a spell scroll card at random », F5815 p. 6) ;
     * `quantite` tirages SANS remise (deux parchemins ne sont pas le même). Le hasard est celui du conteneur
     * (`Randomizer`, à graine fixe en test) ; chaque tirage est remis par `effetObjet()`, comme un objet nommé.
     */
    private function effetObjetAuHasard(Quete $quete, array $effet, ?Personnage $heros): array
    {
        if (isset($effet['au_heros_du_geste'])) {
            $heros = $this->heroDuGeste($quete, (int) $effet['au_heros_du_geste']) ?? $heros;
        }
        $parmi = array_values(array_unique(array_filter((array) ($effet['parmi'] ?? []), 'is_string')));
        $n = min(count($parmi), max(1, (int) ($effet['quantite'] ?? 1)));
        $tires = $n === 0 ? [] : (array) app(\Random\Randomizer::class)->pickArrayKeys($parmi, $n);
        $tires = app(\Random\Randomizer::class)->shuffleArray($tires);

        return ['tirages' => array_map(fn (int $k) => $this->effetObjet($quete, ['slug' => $parmi[$k]], $heros), $tires)];
    }

    /**
     * Lot E1 — des figures POSÉES quittent le plateau sans tomber. La colonne `etat` n'a que `actif` et `vaincu` (énumération
     * en base, jamais élargie sans migration) : la figure passe `vaincu`, SANS case, marquée `habillage.retire` — elle ne
     * passe pas par `MoteurDegats`, donc ni note `mort` / `morts` ni « salle vidée » ; une fin `vaincre` la compte en
     * revanche comme hors de combat (choix écrit). Déjà tombée ou partie : rien.
     */
    private function effetRetirer(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $poses = self::figuresPosees($quete);
        $retires = [];
        foreach (array_map('intval', (array) ($effet['monstres'] ?? [])) as $i) {
            $figure = $poses[$i] ?? null;
            if ($figure !== null && $figure->etat === 'actif') {
                $figure->update(['etat' => 'vaincu', 'position_x' => null, 'position_y' => null,
                    'habillage' => [...(array) $figure->habillage, 'retire' => true]]);
                $retires[] = $figure->nomAffiche();
            }
        }

        return ['retires' => $retires];
    }

    /** Lot E2 (*First Light* q. 6) — la bataille s'ouvre (`Bataille::ouvrir()`). */
    private function effetBataille(Quete $quete, array $effet, ?Personnage $heros): array
    {
        return app(Bataille::class)->ouvrir($quete, $effet);
    }

    /**
     * Lot E2 (*First Light* q. 4 B) — `nombre` cartes (4) du paquet d'équipement, tirées sans remise ; le héros garde la moins
     * chère (à prix égal, la première tirée). Le paquet : les cartes Hasbro du registre (`config/cartes.php`, `equipement`).
     */
    private function effetEquipementLeMoinsCher(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $noms = array_column((array) config('cartes.equipement.cartes', []), 'objet');
        $paquet = \App\Models\Objet::query()->whereIn('nom', $noms)->whereNotNull('prix_base')->orderBy('id')->get()->values()->all();
        $n = min(count($paquet), max(1, (int) ($effet['nombre'] ?? 4)));
        if ($n === 0) {
            return ['cartes' => [], 'garde' => null];
        }
        $tires = app(\Random\Randomizer::class)->shuffleArray((array) app(\Random\Randomizer::class)->pickArrayKeys($paquet, $n));
        $cartes = array_map(fn (int $k) => $paquet[$k], $tires);
        $garde = array_reduce($cartes, fn ($meilleure, $o) => $meilleure === null || (int) $o->prix_base < (int) $meilleure->prix_base ? $o : $meilleure);
        $don = $this->effetObjet($quete, ['slug' => CatalogueConstructeur::slug($garde->nom)], $heros);

        return ['nom' => $heros?->nom, 'cartes' => array_map(fn ($o) => $o->nom.' ('.(int) $o->prix_base.' po)', $cartes),
            'garde' => $garde->nom, 'don' => $don];
    }

    /** Lot E2 (*First Light* q. 3 C) — la Bénédiction ou la Malédiction de l'Oracle, écrite sur la fiche du héros (`MoteurOracle`). */
    private function effetOracle(Quete $quete, array $effet, ?Personnage $heros): array
    {
        if ($heros === null) {
            return ['don' => null];
        }
        $oracle = app(\App\Partie\MoteurOracle::class);
        ($effet['don'] ?? null) === 'malediction' ? $oracle->accorderMalediction($heros) : $oracle->accorderBenediction($heros);

        return ['nom' => $heros->nom, 'don' => ($effet['don'] ?? null) === 'malediction' ? 'malediction' : 'benediction'];
    }

    /** Lot E2 (*Wizards of Morcar* q. 3 A) — des cartes de trésor tirées ; le héros choisira (menu forcé) celle qu'il garde. */
    private function effetCartesAuChoix(Quete $quete, array $effet, ?Personnage $heros): array
    {
        if ($heros === null) {
            return ['cartes' => []];
        }
        $cartes = app(CartesAuChoix::class)->tirer($quete, $heros, (int) ($effet['nombre'] ?? 2));

        return ['nom' => $heros->nom, 'cartes' => array_map([CartesAuChoix::class, 'libelle'], $cartes)];
    }

    /** Lot E2 (*Jungles of Delthrak*, q. 14) — toutes les figures actives du plateau sont vaincues et retirées. */
    private function effetVaincreTous(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $vaincus = [];
        foreach ($quete->instancesMonstres()->where('etat', 'actif')->whereNotNull('position_x')->with('monstre')->get() as $figure) {
            $figure->update(['etat' => 'vaincu', 'pv_body' => 0, 'position_x' => null, 'position_y' => null,
                'habillage' => [...(array) $figure->habillage, 'retire' => true]]);
            $vaincus[] = $figure->nomAffiche();
        }

        return ['vaincus' => $vaincus];
    }

    /** Lot E1 — le meuble posé disparaît : il cesse de bloquer (le drapeau `detruit` de la grille), SANS compter pour « détruit ». */
    private function effetRetirerMeuble(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $index = (int) ($effet['mobilier'] ?? -1);
        $carte = $quete->carte;
        $grille = (array) ($carte?->grille ?? []);
        if (! isset($grille['mobilier'][$index]) || ! empty($grille['mobilier'][$index]['detruit'])) {
            return ['mobilier' => $index, 'retire' => false];
        }
        $grille['mobilier'][$index]['detruit'] = true;
        $grille['mobilier'][$index]['retire'] = true;
        $carte->update(['grille' => $grille]);
        $nom = \App\Models\Mobilier::find((int) ($grille['mobilier'][$index]['mobilier_id'] ?? 0))?->nom;

        return ['mobilier' => $index, 'retire' => true, 'nom' => $nom];
    }

    /**
     * Lot E4 — LE GLISSEMENT D'UN MEUBLE : `MoteurMobilier::glisser()` est le seul point d'écriture de sa case. La note ne
     * joue ce lecteur qu'après `glissadeBloquee()` (la case est libre, sauf un événement entre-temps : alors rien ne bouge
     * et le résultat le dit, `glisse: false`). Une note ne glisse qu'au PREMIER niveau de ses effets (validation).
     */
    private function effetGlisserMeuble(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $index = (int) ($effet['mobilier'] ?? -1);

        return ['mobilier' => $index, ...app(MoteurMobilier::class)->glisser($quete, $index, (string) ($effet['direction'] ?? ''))];
    }

    /**
     * Lot E4 suite (*First Light* q. 7 : « move the chair to an unoccupied square in the room ») — le meuble posé est porté sur la
     * case que l'auteur a choisie. `MoteurMobilier::deplacer()` est le seul point d'écriture ; une case prise entre-temps ne
     * laisse rien bouger (la note reste armée, `glissadeBloquee()`).
     */
    private function effetDeplacerMeuble(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $index = (int) ($effet['mobilier'] ?? -1);

        return ['mobilier' => $index, ...app(MoteurMobilier::class)->deplacer($quete, $index, (int) ($effet['x'] ?? 0), (int) ($effet['y'] ?? 0))];
    }

    /**
     * Lot E4 suite (*Dread Moon* q. 7 D : « the statue here casts the Dread spell Fear on them ») — le Dread lance un sort de
     * CONTRÔLE à rupture par Mind sur le héros qui déclenche, par l'ordre d'un piège (`MoteurDread::lancerSortDePiege()`), lancé
     * par la statue. Sans héros, ou sans le sort au catalogue, rien n'est lancé — et le résultat le dit.
     */
    private function effetLancerSortSurHeros(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $sort = $this->catalogue->index('sorts_dread')[(string) ($effet['sort'] ?? '')] ?? null;
        $etat = $heros === null ? null : $quete->etatsPersonnages()->where('personnage_id', $heros->id)->first();

        if ($sort === null || $etat === null) {
            return ['sort' => $sort?->nom, 'type' => 'sort_dread', 'resultats' => []];
        }

        return app(\App\Partie\MoteurDread::class)->lancerSortDePiege($quete, (string) $sort->nom, $etat, 'la statue', 'La statue');
    }

    /**
     * Lot E4 — la première glissade de la note que sa case d'arrivée empêche : `{mobilier, nom, raison}`, ou `null`. Lue
     * avant toute consommation : c'est ce qui laisse la note armée (voir `signaler()`).
     *
     * @param  array<string, mixed>  $note
     * @return array{mobilier: int, nom: ?string, raison: string}|null
     */
    private function glissadeBloquee(Quete $quete, array $note): ?array
    {
        foreach ((array) ($note['alors'] ?? []) as $effet) {
            if (! is_array($effet)) {
                continue;
            }

            // Lot E4 suite : le meuble porté sur une case choisie suit la même règle que la glissade (`deplacer_meuble`).
            $index = (int) ($effet['mobilier'] ?? -1);
            $raison = match ($effet['effet'] ?? null) {
                MotsClesQuete::GLISSER_MEUBLE => app(MoteurMobilier::class)->raisonGlissade($quete, $index, (string) ($effet['direction'] ?? '')),
                MotsClesQuete::DEPLACER_MEUBLE => app(MoteurMobilier::class)->raisonDeplacement($quete, $index, (int) ($effet['x'] ?? 0), (int) ($effet['y'] ?? 0)),
                default => null,
            };

            if ($raison !== null) {
                $entree = (array) data_get($quete->carte?->grille, "mobilier.{$index}", []);
                $nom = isset($entree['mobilier_id']) ? \App\Models\Mobilier::find((int) $entree['mobilier_id'])?->nom : null;

                return ['mobilier' => $index, 'nom' => $nom, 'raison' => $raison, 'effet' => (string) $effet['effet']];
            }
        }

        return null;
    }

    /**
     * Lot E4 — une note DONT LA GLISSADE EST BLOQUÉE s'annonce sans se jouer : aucun effet n'a eu lieu, rien n'est
     * consommé, et le fil dit pourquoi le meuble ne bouge pas (`LignesEffetsAutomatiques::noteDeQuete()`).
     *
     * @param  array<string, mixed>  $note
     * @param  array{mobilier: int, nom: ?string, raison: string}  $bloque
     * @return array<string, mixed>
     */
    private function annonceGlissadeBloquee(Quete $quete, array $note, string $declencheur, ?Personnage $heros, array $bloque): array
    {
        $payload = [
            'type' => 'note_de_quete',
            'repere' => (string) ($note['repere'] ?? ''),
            'declencheur' => $declencheur,
            'personnage' => $heros?->nom,
            'effets' => [['effet' => $bloque['effet'] ?? MotsClesQuete::GLISSER_MEUBLE, 'mobilier' => $bloque['mobilier'], 'nom' => $bloque['nom'],
                'glisse' => false, 'raison' => $bloque['raison']]],
        ];

        app(TamponAnnonces::class)->annoncer(
            $quete->groupe,
            $payload,
            $heros === null ? null : ['type' => 'personnage', 'id' => $heros->id, 'nom' => $heros->nom],
        );

        return $payload;
    }

    /**
     * Lot E1 — la porte se ferme et disparaît : close, au verrou `note` qu'aucune note n'ouvre plus (la porte que seule une
     * note ouvre, `MoteurPortes::VERROU_NOTE`), jamais une ouverture à main nue. Un héros dans son embrasure n'est pas écrasé :
     * la porte, posée sur une arête, n'occupe pas sa case.
     */
    private function effetMurerPorte(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $index = (int) ($effet['porte'] ?? -1);
        $carte = $quete->carte;
        $grille = (array) ($carte?->grille ?? []);
        if (! isset($grille['portes'][$index])) {
            return ['porte' => $index, 'muree' => false];
        }
        $grille['portes'][$index]['etat'] = MoteurPortes::ETAT_VERROUILLEE;
        $grille['portes'][$index]['verrou'] = ['type' => MoteurPortes::VERROU_NOTE];
        $grille['portes'][$index]['muree'] = true;
        $carte->update(['grille' => $grille]);

        return ['porte' => $index, 'muree' => true];
    }

    /** Lot E1 — le bloc de la case disparaît : celui qu'une note a fait tomber, ou celui de l'auteur (la case redevient du couloir). */
    private function effetRetirerBloc(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $x = (int) ($effet['x'] ?? -1);
        $y = (int) ($effet['y'] ?? -1);
        $carte = $quete->carte;
        $grille = (array) ($carte?->grille ?? []);
        $avant = count((array) ($grille['pieges'] ?? []));
        $grille['pieges'] = array_values(array_filter((array) ($grille['pieges'] ?? []),
            fn ($p) => ! ((int) ($p['x'] ?? -1) === $x && (int) ($p['y'] ?? -1) === $y && ($p['etat'] ?? null) === MoteurPieges::ETAT_BLOC)));
        $retire = count($grille['pieges']) < $avant;
        $deLAuteur = collect((array) ($quete->documentConstruit()['blocs'] ?? []))->contains(fn ($b) => (int) ($b['x'] ?? -1) === $x && (int) ($b['y'] ?? -1) === $y);
        if (! $retire && $deLAuteur && ($grille['cases'][$y][$x] ?? null) === 'm') {
            $grille['cases'][$y][$x] = 's';
            $retire = true;
        }
        if ($retire) {
            $carte->update(['grille' => $grille]);
        }

        return ['x' => $x, 'y' => $y, 'retire' => $retire];
    }

    /** Lot E2 — la marche s'arrête ici : drapeau lu (et remis à faux) par `ResolveurTour::signalerEntrees()`. */
    private bool $arretDemande = false;

    private function effetArreter(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $this->arretDemande = true;

        return ['arret' => true];
    }

    /** Une note vient-elle d'arrêter la marche ? Lu une fois : la réponse remet la demande à zéro. */
    public function consommerArret(): bool
    {
        $arret = $this->arretDemande;
        $this->arretDemande = false;

        return $arret;
    }

    /**
     * Lot E2 — on vole le héros qui déclenche : `or` pièces (au plus ce qu'il a, de sa bourse), sinon un objet de son SAC
     * tiré au hasard (jamais ce qu'il porte ou tient). Un sac vide : rien.
     */
    private function effetVoler(Quete $quete, array $effet, ?Personnage $heros): array
    {
        if ($heros === null) {
            return ['vole' => null];
        }
        if (isset($effet['or'])) {
            $bourses = app(Bourses::class);
            $pris = min(max(0, (int) $effet['or']), $bourses->solde($quete->groupe, $heros));
            if ($pris > 0) {
                $bourses->payer($quete->groupe, $pris, $heros);
            }

            return ['vole' => $pris > 0 ? "{$pris} pièces d'or" : null, 'victime' => $heros->nom];
        }
        $equipement = app(\App\Partie\Equipement::class);
        $lignes = $heros->inventaire()->with('objet')->where('emplacement', 'sac')->get()
            ->filter(fn ($l) => $l->objet !== null && $equipement->retirable($l))->values();
        if ($lignes->isEmpty()) {
            return ['vole' => null, 'victime' => $heros->nom];
        }
        $ligne = $lignes[app(\Random\Randomizer::class)->getInt(0, $lignes->count() - 1)];
        $nom = $ligne->objet->nom;
        if ((int) $ligne->quantite > 1) {
            $ligne->decrement('quantite');
        } else {
            $ligne->delete();
        }

        return ['vole' => $nom, 'victime' => $heros->nom];
    }

    /**
     * Lot E2 — les errants de la quête surgissent autour du héros et frappent (`ResolveurTour::surgissementErrant()`, le
     * point de passage de la carte de fouille). Chaque frappe s'annonce comme l'attaque de monstre qu'elle est ; le tour
     * du héros continue (« if the hero has not already taken an action that turn, they may do so after they defend »).
     */
    private function effetErrants(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $etat = $heros === null ? null : $quete->etatsPersonnages()->where('personnage_id', $heros->id)->first();
        if ($etat === null || $etat->position_x === null) {
            return ['monstres' => []];
        }
        $fragment = app(\App\Partie\ResolveurTour::class)->surgissementErrant($quete->groupe, $quete, $heros, $etat);
        if (isset($fragment['rejetons'])) {
            return ['monstres' => [], 'rejetons' => $fragment['rejetons']]; // Spawnling : des jetons, le tour s'arrête
        }
        if (isset($fragment['tour_errant'])) {
            return ['monstres' => [$fragment['tour_errant']['monstre']]]; // Morcar q. 9 : une figure posée a joué son tour
        }
        $noms = isset($fragment['monstres']) ? array_column($fragment['monstres'], 'nom')
            : (isset($fragment['monstre']) ? [$fragment['monstre']['nom']] : []);
        foreach ([$fragment['frappe_errant'] ?? null, ...(array) ($fragment['frappes_errants'] ?? [])] as $frappe) {
            if (is_array($frappe)) {
                app(TamponAnnonces::class)->annoncer($quete->groupe, $frappe,
                    ['type' => 'monstre', 'id' => $frappe['instance_id'] ?? null, 'nom' => (string) ($frappe['monstre'] ?? 'Le monstre errant')]);
            }
        }

        return ['monstres' => $noms, ...(! empty($fragment['errant_indisponible'])
            ? ['indisponible' => true, 'errant_raison' => (string) ($fragment['errant_raison'] ?? '')] : [])];
    }

    /**
     * Lot E2 — le piège de la case se déclenche (`MoteurPieges::declencherParNote()`) : une lame frappe toute sa zone. Le
     * héros qui déclenche en est « l'acteur » ; sans lui (le tour du MJ), le premier héros sur le plateau.
     */
    private function effetDeclencherPiege(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $carte = $quete->carte;
        $x = (int) ($effet['x'] ?? -1);
        $y = (int) ($effet['y'] ?? -1);
        $index = collect((array) ($carte?->grille['pieges'] ?? []))->search(fn ($p) => (int) $p['x'] === $x && (int) $p['y'] === $y);
        $etat = $heros === null
            ? $quete->etatsPersonnages()->whereNotNull('position_x')->with('personnage')->first()
            : $quete->etatsPersonnages()->where('personnage_id', $heros->id)->first();
        if ($index === false || $etat === null || $etat->personnage === null) {
            return ['declenche' => false];
        }
        $resultat = app(MoteurPieges::class)->declencherParNote($quete->groupe, $carte, (int) $index, $etat->personnage, $etat);
        if ($resultat !== null) {
            app(TamponAnnonces::class)->annoncer($quete->groupe, $resultat, ['type' => 'personnage', 'id' => $etat->personnage->id, 'nom' => $etat->personnage->nom]);
        }

        return ['declenche' => $resultat !== null];
    }

    /** Lot E1 — le captif de la quête est libéré, allié du héros qui déclenche (`Escorte::liberer()`). */
    private function effetLibererCaptif(Quete $quete, array $effet, ?Personnage $heros): array
    {
        return ['captif' => app(Escorte::class)->liberer($quete, $heros)];
    }

    /** C5 (lot K6) — des jetons de réputation pour le groupe (ou en moins, jamais sous zéro). */
    private function effetReputation(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $n = (int) ($effet['jetons'] ?? 0);

        return ['jetons' => $n, 'total' => app(Reputation::class)->ajuster($quete->groupe, $n, 'note')];
    }

    /** C5 (lot K6) — l'offre devient un choix au menu ; rien ne se paie ni ne se joue avant qu'un héros l'accepte. */
    private function effetOffre(Quete $quete, array $effet, ?Personnage $heros): array
    {
        app(Reputation::class)->declarer($quete, $effet, $this->repereEnCours);

        return ['libelle' => (string) ($effet['libelle'] ?? '')];
    }

    /** Lot K6 — un mercenaire de la campagne devient engageable (`MercenairesCampagne::debloquer()`). */
    private function effetDebloquerMercenaire(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $nom = app(MercenairesCampagne::class)->debloquer($quete->groupe, (string) ($effet['slug'] ?? ''));

        return ['mercenaire' => $nom];
    }

    private function effetOr(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $or = max(0, (int) ($effet['or'] ?? 0));
        $bourses = app(Bourses::class);

        // PARTAGE (lot E1) : « divided among all surviving heroes » — les héros de la quête, vivants (`Bourses::partager()`,
        // la règle de la récompense de fin : le reste aux premiers dans l'ordre du tour). `par_heros` : autant à chacun.
        return match ($effet['partage'] ?? null) {
            'groupe' => ['or' => $or, 'partage' => 'groupe', 'parts' => $bourses->verser($quete->groupe, $or)],
            'par_heros' => ['or' => $or, 'partage' => 'par_heros', 'parts' => array_merge([], ...array_map(
                fn (array $part) => $bourses->verser($quete->groupe, $part['or'], Personnage::find($part['personnage_id'])),
                $bourses->partager($quete->groupe, $or, chacun: true, parmi: $quete->participants()),
            ))],
            default => ['or' => $or, 'parts' => $bourses->verser($quete->groupe, $or, $heros)],
        };
    }

    /** E2 — l'objet du catalogue entre dans le sac du héros qui déclenche, même plein : c'est un butin de quête. */
    /**
     * Lot E2 (*Wizards of Morcar* q. 2 A : « When the last Golem is defeated, the hero who prayed Unearths an Artifact ») : le
     * premier héros qui a fait le geste de quête `$geste` (`GestesDeQuete`, `quetes.drapeaux._gestes`), ou `null`.
     */
    private function heroDuGeste(Quete $quete, int $geste): ?Personnage
    {
        $id = data_get($quete->relire('drapeaux')->drapeaux, "_gestes.{$geste}.0");

        return $id === null ? null : Personnage::find((int) $id);
    }

    private function effetObjet(Quete $quete, array $effet, ?Personnage $heros): array
    {
        if (isset($effet['au_heros_du_geste'])) {
            $heros = $this->heroDuGeste($quete, (int) $effet['au_heros_du_geste']) ?? $heros;
        }
        $objet = $this->catalogue->index('objets')[(string) ($effet['slug'] ?? '')] ?? null;
        $receveur = $heros ?? $quete->groupe->personnages()
            ->wherePivot('actif', true)
            ->orderBy('groupe_personnages.ordre_initiative')
            ->first();

        if (! $objet instanceof Objet || $receveur === null) {
            return ['objet' => null];
        }

        if (! empty($effet['si_absent_du_groupe']) || isset($effet['sinon'])) {
            $dejaPossede = $quete->groupe->personnages()
                ->wherePivot('actif', true)
                ->whereHas('inventaire', fn ($q) => $q->where('objet_id', $objet->id))
                ->exists();
            if ($dejaPossede) {
                // SINON (lot E1) : « Borin's Armor, unless the heroes already have it — instead finds 550 gold coins ».
                return ['objet' => null, 'deja_possede' => true,
                    ...(isset($effet['sinon']) ? ['effets' => $this->jouerSousEffets($quete, (array) $effet['sinon'], $heros)] : [])];
            }
        }

        $quantite = max(1, (int) ($effet['quantite'] ?? 1));
        $deborde = ! RangementObjet::peutRanger($receveur, $objet, $quantite);
        $ligne = RangementObjet::ranger($objet, (int) $receveur->id, $quantite);
        // INERTE JUSQU'À LA FIN DE LA QUÊTE (lot E2, *First Light* q. 6 D : « the heroes do not know how to activate it and cannot use
        // it until the quest is completed ») : la ligne d'inventaire est retenue dans la quête ; `MoteurCharges::utilisable()` la refuse.
        if (! empty($effet['inerte_en_quete'])) {
            $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
            $drapeaux[\App\Partie\MoteurCharges::OBJETS_INERTES] = array_values(array_unique([...(array) ($drapeaux[\App\Partie\MoteurCharges::OBJETS_INERTES] ?? []), (int) $ligne->id]));
            $quete->update(['drapeaux' => $drapeaux]);
        }

        return [
            'objet' => ['id' => $objet->id, 'nom' => $objet->nom],
            'quantite' => $quantite,
            'receveur' => $receveur->nom,
            ...(! empty($effet['inerte_en_quete']) ? ['inerte' => true] : []),
            ...($deborde ? ['sac_deborde' => true] : []),
        ];
    }

    /** E3 — des monstres du catalogue apparaissent, révélés, sur les cases écrites (ou la plus proche si prise). */
    /**
     * E4 — les figures `inactif` désignées s'éveillent (René, 2026-11-20 ; *Witch Lord* q. 7, porte B : « the magical ice
     * shatters and the Forgotten Legion moves to attack on Zargon's turn »). Le réveil des dormants
     * (`MoteurDormants::eveillerDesignees()`, lot E4 : toute figure désignée encore endormie), annoncé au fil ; elles jouent à la
     * phase suivante du MJ.
     */
    private function effetEveiller(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $instances = self::figuresPosees($quete);
        $figures = collect((array) ($effet['monstres'] ?? []))
            ->map(fn ($i) => $instances->get((int) $i))
            ->filter(fn ($m) => $m !== null && $m->etat === 'actif');
        $fils = app(\App\Partie\MoteurDormants::class)->eveillerDesignees($figures->values());
        foreach ($fils as $fil) {
            app(TamponAnnonces::class)->annoncer($quete->groupe, $fil, null);
        }

        return ['eveilles' => array_column($fils, 'monstre')];
    }

    /**
     * Lot E4 — LES FIGURES DÉSIGNÉES JOUENT LEUR TOUR MAINTENANT, avant les héros (*Spirit Queen's Torment* p. 8, quête 5 note B :
     * « the undead take a turn before the heroes »). Les rangs (`monstres`) sont ceux de `quete.monstres`, lus comme `eveiller`.
     * Le lecteur de la figure est `ResolveurTour::jouerTourDesFigures()` : une figure non révélée ou inactive ne joue pas.
     */
    private function effetJouerTour(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $instances = self::figuresPosees($quete);
        $figures = collect((array) ($effet['monstres'] ?? []))
            ->map(fn ($i) => $instances->get((int) $i))
            ->filter(fn ($m) => $m !== null)
            ->values()
            ->all();

        // Les noms de celles qui ONT joué (une figure inactive ou non révélée ne joue pas, et le fil ne le prétend pas).
        return ['monstres' => app(ResolveurTour::class)->jouerTourDesFigures($quete->groupe, $quete, $figures)];
    }

    private function effetApparition(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $catalogue = $this->catalogue->index('monstres');
        $apparus = [];
        $poses = (array) ($effet['monstres'] ?? []);
        if (! empty($effet['nombre_d6'])) {
            $nb = app(\App\Engine\Des\LanceurDes::class)->d6();
            $poses = array_slice($poses, 0, $nb);
        }
        // `au_hasard` (lot E2, Delthrak q. 14) : une seule pose, tirée au hasard (le `Randomizer` du conteneur, à graine en test).
        if (! empty($effet['au_hasard']) && $poses !== []) {
            $poses = [array_values($poses)[app(\Random\Randomizer::class)->getInt(0, count($poses) - 1)]];
        }

        $etatHeros = ! empty($effet['pres_du_heros']) && $heros !== null
            ? $quete->etatsPersonnages()->where('personnage_id', $heros->id)->whereNotNull('position_x')->where('tombe', false)->first()
            : null;

        $salles = (array) ($quete->carte?->grille['salles'] ?? []);
        $suivies = (array) data_get($quete->relire('drapeaux')->drapeaux, '_apparitions', []);

        foreach ($poses as $pose) {
            $monstre = $catalogue[(string) ($pose['slug'] ?? '')] ?? null;

            if ($monstre === null) {
                continue;
            }

            // Lot E2 (*First Light* q. 8 : « Place one Dread Warrior on the stairway (if revealed) unless one is already placed ») :
            // `si_decouverte` — la case de pose doit être en zone découverte (salle découverte, case de couloir vue) ;
            // `une_a_la_fois` — rien ne paraît tant que la figure née de cette pose est encore debout.
            $clePose = $this->repereEnCours.':'.($pose['slug'] ?? '').'@'.(int) ($pose['x'] ?? 0).','.(int) ($pose['y'] ?? 0);
            if (! empty($effet['si_decouverte'])) {
                $px = (int) ($pose['x'] ?? 0);
                $py = (int) ($pose['y'] ?? 0);
                $salle = \App\Partie\Salles::indexDe($salles, $px, $py);
                $vue = $salle !== null ? in_array($salle, $quete->sallesDecouvertes(), true) : isset((app(CouloirsVus::class)->vus($quete) ?? [])["{$px},{$py}"]);
                if (! $vue) {
                    continue;
                }
            }
            if (! empty($effet['une_a_la_fois']) && isset($suivies[$clePose])
                && $quete->instancesMonstres()->whereKey((int) $suivies[$clePose])->where('etat', 'actif')->exists()) {
                continue;
            }

            // La grille est relue à chaque figure : celle qui vient de naître occupe sa case. `pres_du_heros` (lot E2, Delthrak
            // q. 6 C : « place a Blightcrawler next to that hero. It immediately attacks ») : au plus près du héros qui déclenche.
            $grille = FabriqueGrille::pour($quete->fresh());
            $place = $etatHeros !== null
                ? CaseLibre::proche($grille, (int) $etatHeros->position_x, (int) $etatHeros->position_y)
                : CaseLibre::iciOuProche($grille, (int) $pose['x'], (int) $pose['y']);

            if ($place === null) {
                // Aucune case libre alentour : la figure ne paraît pas, et l'annonce ne la nomme pas.
                $apparus[] = ['sans_place' => true];

                continue;
            }

            $pvBody = isset($pose['pv_body']) ? (int) $pose['pv_body'] : (int) $monstre->pv_body;
            $pvMind = isset($pose['pv_mind']) ? (int) $pose['pv_mind'] : (int) $monstre->pv_mind;
            $instance = $quete->instancesMonstres()->create([
                'monstre_id' => $monstre->id,
                'pv_body' => $pvBody,
                'pv_body_max' => $pvBody,
                'pv_mind' => $pvMind,
                'position_x' => $place['x'],
                'position_y' => $place['y'],
                'etat' => 'actif',
                'elite' => false,
                'revele' => true, // posée sous les yeux des héros
                'habillage' => InstanceMonstre::habillageDeQuete((array) $pose, $this->catalogue),
            ]);

            // Le nom AFFICHÉ de la figure (`InstanceMonstre::nomAffiche()`), jamais le nom de catalogue.
            $apparus[] = ['nom' => $instance->nomAffiche(), 'instance_id' => $instance->id, 'x' => $place['x'], 'y' => $place['y']];
            if (! empty($effet['une_a_la_fois'])) {
                $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
                $drapeaux['_apparitions'][$clePose] = (int) $instance->id;
                $quete->update(['drapeaux' => $drapeaux]);
            }

            // « It immediately attacks » : la frappe du surgissement de l'errant (au contact, huit voisines), annoncée comme
            // l'attaque de monstre qu'elle est.
            if ($etatHeros !== null) {
                $frappe = app(\App\Partie\ResolveurTour::class)->frappeDuSurgissement($quete->groupe, $instance->fresh(), $etatHeros->fresh());
                if ($frappe !== null) {
                    app(TamponAnnonces::class)->annoncer($quete->groupe, $frappe, ['type' => 'monstre', 'id' => $instance->id, 'nom' => $instance->nomAffiche()]);
                }
            }
        }

        return ['monstres' => $apparus];
    }

    /** E7 — des points de Corps perdus par le héros qui déclenche (ou tous ceux de sa salle si `toute_la_salle`), par `MoteurDegats` (réductions comprises). */
    private function effetDegats(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $body = max(0, (int) ($effet['body'] ?? 0));

        if ($heros === null || $body === 0) {
            return ['degats' => 0];
        }

        // Lot K5n (*Quest for the Spirit Blade*, q. 13) : `sur_jet` (et `avec_casque` si le héros porte un Casque)
        // lance 1d6 rouge ; en dessous du seuil, le héros esquive l'éboulement sans perdre de point de Corps.
        $jet = null;
        if (isset($effet['sur_jet'])) {
            $seuil = (int) $effet['sur_jet'];
            if (isset($effet['avec_casque'])
                && $heros->inventaire()->where('equipe', true)->whereHas('objet', fn ($q) => $q->where('nom', 'Casque'))->exists()) {
                $seuil = (int) $effet['avec_casque'];
            }
            $jet = app(\App\Engine\Des\LanceurDes::class)->d6();
            if ($jet < $seuil) {
                return ['degats' => 0, 'nom' => $heros->nom, 'jet' => $jet];
            }
        }

        // Lot K5o (*Belorn's Mine*, q. 8 note A ; *Grin's Crag*, q. 10 note A) : `toute_la_salle: true` blesse tous les
        // héros debout présents dans la même salle que le héros qui déclenche.
        // Lot E2 (*Spirit Queen's Torment*, q. 7 D : « bolts of lightning strike each hero ») : `tous_les_heros` — chaque héros
        // debout de la quête, où qu'il soit.
        if (! empty($effet['toute_la_salle']) || ! empty($effet['tous_les_heros'])) {
            $cibles = ! empty($effet['tous_les_heros'])
                ? $quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->with('personnage')->get()->pluck('personnage')->filter()->values()->all()
                : $this->herosDansMemeSalle($quete, $heros);
            $total = 0;
            $touches = [];
            foreach ($cibles as $cible) {
                $defense = ! empty($effet['jet_defense']) ? $this->defendreContre($cible, $body) : null;
                $s = (int) app(MoteurDegats::class)->infligerAHeros($cible, $defense['reste'] ?? $body, MoteurDegats::SOURCE_PIEGE, ['note_de_quete' => true]);
                $total += $s;
                $touches[] = ['nom' => $cible->nom, 'degats' => $s, ...($defense !== null ? ['defense' => $defense['faces'], 'pares' => $defense['pares']] : [])];
            }

            return ['degats' => $total, 'nom' => $heros->nom, 'cibles' => $touches, ...($jet !== null ? ['jet' => $jet] : [])];
        }

        // Lot E2 (*The Crypt of Perpetual Darkness*, q. 7 B : « The hero must roll their Defend dice against 3 points of damage
        // from the glowing ooze ») : `jet_defense` — ses dés de défense, chaque bouclier blanc pare un point.
        $defense = ! empty($effet['jet_defense']) ? $this->defendreContre($heros, $body) : null;
        // Lot E2 (*First Light* q. 6 D : « The hero must roll two movement dice. For each roll result of 6, the damage is reduced by
        // 1 point ») : `reduit_par_six: n` — n dés rouges, chaque 6 ôte un point.
        $sixes = null;
        if (isset($effet['reduit_par_six'])) {
            $des = [];
            for ($i = 0; $i < max(1, (int) $effet['reduit_par_six']); $i++) {
                $des[] = app(\App\Engine\Des\LanceurDes::class)->d6();
            }
            $sixes = ['des' => $des, 'reduits' => count(array_filter($des, fn (int $d) => $d === 6))];
        }
        $aSubir = max(0, ($defense['reste'] ?? $body) - ($sixes['reduits'] ?? 0));
        $subis = app(MoteurDegats::class)->infligerAHeros($heros, $aSubir, MoteurDegats::SOURCE_PIEGE, ['note_de_quete' => true]);

        return ['degats' => (int) $subis, 'nom' => $heros->nom, ...($jet !== null ? ['jet' => $jet] : []),
            ...($sixes !== null ? ['body' => $body, 'des_reduction' => $sixes['des'], 'reduits' => $sixes['reduits']] : []),
            ...($defense !== null ? ['body' => $body, 'defense' => $defense['faces'], 'pares' => $defense['pares']] : [])];
    }

    /**
     * Lot E2 — le héros lance ses dés de défense (le SEUL calcul qui fasse foi, `MoteurSorts::desDefenseHeros()`) contre
     * `$body` points : chaque bouclier blanc (le bouclier des héros) en pare un.
     *
     * @return array{faces: list<string>, pares: int, reste: int}
     */
    private function defendreContre(Personnage $heros, int $body): array
    {
        $lanceur = app(\App\Engine\Des\LanceurDes::class);
        $faces = [];
        for ($i = 0, $n = app(\App\Partie\MoteurSorts::class)->desDefenseHeros($heros->fresh()); $i < $n; $i++) {
            $faces[] = $lanceur->deCombat();
        }
        $pares = count(array_filter($faces, fn (\App\Engine\Des\FaceDeCombat $f) => $f === \App\Engine\Des\FaceDeCombat::BouclierBlanc));

        return ['faces' => array_map(fn (\App\Engine\Des\FaceDeCombat $f) => $f->value, $faces), 'pares' => $pares, 'reste' => max(0, $body - $pares)];
    }

    /**
     * Tous les héros debout dans la même salle que `$heros` (ou `[$heros]` s'il est en couloir).
     *
     * @return list<Personnage>
     */
    private function herosDansMemeSalle(Quete $quete, Personnage $heros): array
    {
        $etatHeros = $quete->etatsPersonnages()->where('personnage_id', $heros->id)->first();
        if ($etatHeros === null || $etatHeros->horsPlateau()) {
            return [$heros];
        }
        $salles = (array) ($quete->carte?->grille['salles'] ?? []);
        $salleIdx = \App\Partie\Salles::indexDe($salles, (int) $etatHeros->position_x, (int) $etatHeros->position_y);
        if ($salleIdx === null) {
            return [$heros];
        }

        $cibles = [];
        foreach ($quete->etatsPersonnages()->where('tombe', false)->with('personnage')->orderBy('id')->get() as $etat) {
            if ($etat->personnage !== null && ! $etat->horsPlateau()
                && \App\Partie\Salles::indexDe($salles, (int) $etat->position_x, (int) $etat->position_y) === $salleIdx) {
                $cibles[] = $etat->personnage;
            }
        }

        return $cibles !== [] ? $cibles : [$heros];
    }

    /** E10 — le drapeau est posé sur la quête (`quetes.drapeaux`) ; il ne s'annonce pas, il se LIT. */
    private function effetDrapeau(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $nom = (string) ($effet['nom'] ?? '');
        // Lot K5h : `campagne: true` le pose sur le GROUPE, d'une quête à l'autre ; sinon sur la quête.
        if (($effet['campagne'] ?? false) === true) {
            $quete->poserDrapeauDeCampagne($nom);

            return ['nom' => $nom, 'campagne' => true];
        }
        $quete->poserDrapeau($nom);

        return ['nom' => $nom];
    }

    /**
     * E6 (lot K5a) — la porte `porte` de `quete.portes` s'ouvre, quel que soit son verrou, et les salles qu'elle borde se
     * révèlent : `ResolveurTour::ouvrirPorteParNote()`, la couture des ouvertures sans héros. Déjà ouverte : rien.
     * Elle ne SIGNALE pas `ouverture_porte` : une note n'en déclenche pas une autre.
     */
    private function effetOuvrirPorte(Quete $quete, array $effet, ?Personnage $heros): array
    {
        // LA PORTE DE SORTIE verrouillée (René, 2026-11-20) : `Classique\VerrouDeSortie`, son seul point de passage.
        if (($effet['porte'] ?? null) === 'sortie') {
            $ouverte = app(VerrouDeSortie::class)->deverrouiller($quete);

            // Déjà déverrouillée : `deja` le dit, pour que le fil n'annonce pas une ouverture (lot E4, remarque 6).
            return ['porte' => 'sortie', 'ouverte' => $ouverte, ...($ouverte ? [] : ['deja' => true])];
        }
        $index = (int) ($effet['porte'] ?? -1);
        $ouverte = app(ResolveurTour::class)->ouvrirPorteParNote($quete, $index);

        return ['porte' => $index, 'ouverte' => $ouverte, ...($ouverte ? [] : $this->porteDejaLa($quete, $index))];
    }

    /**
     * LA PORTE QU'UNE NOTE TROUVE DÉJÀ DANS L'ÉTAT QU'ELLE VISE (lot E4, remarque 6, 2026-11-29) : `deja` et l'identité de la
     * porte — sa case et son côté —, pour que le fil dise laquelle, et que c'était déjà le cas. `[]` si la porte n'existe pas
     * (rien à dire : la note visait une porte absente, et le fil se tait comme avant).
     *
     * @return array<string, mixed>
     */
    private function porteDejaLa(Quete $quete, int $index): array
    {
        $porte = data_get($quete->carte?->grille, "portes.{$index}");

        return is_array($porte)
            ? ['deja' => true, 'case' => ['x' => (int) $porte['x'], 'y' => (int) $porte['y']], 'cote' => (string) ($porte['cote'] ?? '')]
            : [];
    }

    /**
     * E6 (lot K5b) — un bloc tombe sur la case écrite, s'il est LIBRE (ni figure, ni meuble, ni bloc, ni embrasure de
     * porte close : `Grille::estTraversable()`). Décision écrite : sur une case prise, rien ne tombe — un bloc posé
     * ailleurs que là où l'auteur l'a dessiné pourrait fermer un autre chemin — et l'annonce le dit.
     */
    private function effetBloc(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $x = (int) ($effet['x'] ?? -1);
        $y = (int) ($effet['y'] ?? -1);
        $carte = $quete->carte;
        $libre = $carte !== null && FabriqueGrille::pour($quete->fresh())->estTraversable($x, $y);

        if ($libre) {
            app(MoteurPieges::class)->poserBloc($carte, $x, $y);
        }

        return ['x' => $x, 'y' => $y, 'tombe' => $libre];
    }

    /** E5 (lot K5b) — la porte secrète `porte` de `quete.portes` est révélée à tous ; déjà connue : rien. */
    private function effetRevelerPorte(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $index = (int) ($effet['porte'] ?? -1);
        $carte = $quete->carte;

        $revelee = $carte !== null && app(MoteurPortes::class)->revelerParNote($carte, $index);

        // Déjà révélée (ou pas secrète) : `deja`, avec la porte — le fil le dit (lot E4, remarque 6).
        return ['porte' => $index, 'revelee' => $revelee, ...($revelee || $carte === null ? [] : $this->porteDejaLa($quete, $index))];
    }

    /**
     * E8 (lot K5f) — le héros qui déclenche est emporté sur la case écrite, ou la plus proche libre (`CaseLibre`, comme
     * une apparition) ; la salle d'arrivée se révèle (`ResolveurTour::revelerSalleEn()`). Sans héros dans le donjon, ou
     * sans case libre alentour : rien.
     */
    private function effetTeleporter(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $etat = $heros === null ? null : $quete->etatsPersonnages()->where('personnage_id', $heros->id)->first();
        if ($etat === null || $etat->horsPlateau()) {
            return ['teleporte' => false, 'nom' => $heros?->nom];
        }

        $cibleX = (int) ($effet['x'] ?? -1);
        $cibleY = (int) ($effet['y'] ?? -1);
        $jet = null;

        // Lot K5o (*Grin's Crag* q. 10 note A ; *The Cold Halls* q. 2 note A) : `destinations_d6` lance 1d6 rouge pour
        // choisir par quelle porte / case le héros ressort de la salle tournante ou du Nuage de la Terreur.
        if (is_array($effet['destinations_d6'] ?? null)) {
            $jet = app(\App\Engine\Des\LanceurDes::class)->d6();
            $dest = $effet['destinations_d6'][(string) $jet] ?? null;
            if (is_array($dest) && isset($dest['x'], $dest['y'])) {
                $cibleX = (int) $dest['x'];
                $cibleY = (int) $dest['y'];
            }
        }

        $place = CaseLibre::iciOuProche(
            FabriqueGrille::pour($quete->fresh(), exceptPersonnageId: (int) $heros->id),
            $cibleX,
            $cibleY,
        );
        if ($place === null) {
            return ['teleporte' => false, 'nom' => $heros->nom, ...($jet !== null ? ['jet' => $jet] : [])];
        }

        $etat->update(['position_x' => $place['x'], 'position_y' => $place['y']]);
        app(ResolveurTour::class)->revelerSalleEn($quete, $place['x'], $place['y'], $heros);

        return ['teleporte' => true, 'nom' => $heros->nom, 'x' => $place['x'], 'y' => $place['y'], ...($jet !== null ? ['jet' => $jet] : [])];
    }

    /**
     * E9 (lot K5o, *The Cold Halls* q. 2 note D) — détruit l'objet `slug` dans l'inventaire du héros qui déclenche (ou de
     * tous les héros présents dans sa salle si `toute_la_salle: true`), et recalcule ses statistiques de combat.
     */
    private function effetDetruireObjet(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $objet = $this->catalogue->index('objets')[(string) ($effet['slug'] ?? '')] ?? null;
        if (! $objet instanceof Objet || $heros === null) {
            return ['detruits' => []];
        }

        $cibles = ! empty($effet['toute_la_salle']) ? $this->herosDansMemeSalle($quete, $heros) : [$heros];
        $detruits = [];

        foreach ($cibles as $cible) {
            $supprimes = $cible->inventaire()->where('objet_id', $objet->id)->delete();
            if ($supprimes > 0) {
                app(\App\Partie\Equipement::class)->recalculerCombat($cible->fresh());
                $detruits[] = ['personnage' => $cible->nom, 'objet' => $objet->nom];
            }
        }

        return ['objet' => $objet->nom, 'detruits' => $detruits];
    }

    /** Lot E2 (*Prophecy of Telor*, q. 4 D, q. 6 C) — le héros qui déclenche apprend ce sort de Dread, pour la campagne. */
    private function effetApprendreSortDread(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $sort = $this->catalogue->index('sorts_dread')[(string) ($effet['sort'] ?? '')] ?? null;
        if ($sort === null || $heros === null) {
            return ['sort' => null];
        }

        return ['nom' => $heros->nom, 'sort' => (string) $sort->nom, 'appris' => app(TalismanDeTelor::class)->apprendre($heros, (string) $sort->nom)];
    }

    /** Lot E2 (*Spirit Queen's Torment*, q. 8 B) — le héros récupère du Corps et/ou de l'Esprit, jusqu'au maximum. */
    private function effetSoigner(Quete $quete, array $effet, ?Personnage $heros): array
    {
        if ($heros === null) {
            return ['body' => 0, 'mind' => 0];
        }
        $heros->refresh();
        $gain = static fn (mixed $voulu, int $actuel, int $max): int => max(0, min($max - $actuel, $voulu === 'tout' ? $max : (int) $voulu));
        $body = $gain($effet['body'] ?? 0, (int) $heros->pv_body, (int) $heros->pv_body_max);
        $mind = $gain($effet['mind'] ?? 0, (int) $heros->pv_mind, (int) $heros->pv_mind_max);
        $heros->update(['pv_body' => (int) $heros->pv_body + $body, 'pv_mind' => (int) $heros->pv_mind + $mind]);

        return ['nom' => $heros->nom, 'body' => $body, 'mind' => $mind];
    }

    /**
     * Lot E4 (*Jungles of Delthrak* q. 11 E : « 5: The hero's maximum number of Mind Points increases by 1 ») — le MAXIMUM de Corps
     * et/ou d'Esprit du héros qui déclenche augmente ; la valeur courante ne bouge pas. Le gain est noté sous `cle`, par héros, dans
     * `quetes.drapeaux._maxima`, pour qu'un `reprendre_maximum` le retire. Rien du RPG : une note n'existe que dans une quête construite.
     */
    private function effetMaximum(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $cle = (string) ($effet['cle'] ?? '');
        $body = max(0, (int) ($effet['body'] ?? 0));
        $mind = max(0, (int) ($effet['mind'] ?? 0));

        if ($heros === null || $cle === '' || $body + $mind === 0) {
            return ['body' => 0, 'mind' => 0];
        }

        $heros->refresh();
        $heros->pv_body_max = (int) $heros->pv_body_max + $body;
        $heros->pv_mind_max = (int) $heros->pv_mind_max + $mind;
        $heros->save();

        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        $cumul = (array) ($drapeaux['_maxima'][$heros->id][$cle] ?? []);
        $drapeaux['_maxima'][$heros->id][$cle] = [
            'body' => (int) ($cumul['body'] ?? 0) + $body,
            'mind' => (int) ($cumul['mind'] ?? 0) + $mind,
        ];
        $quete->update(['drapeaux' => $drapeaux]);

        return ['nom' => $heros->nom, 'body' => $body, 'mind' => $mind,
            'pv_body_max' => (int) $heros->pv_body_max, 'pv_mind_max' => (int) $heros->pv_mind_max];
    }

    /**
     * Lot E4 (*Jungles of Delthrak* q. 11 E : « If a hero attempts to drink more than once, the effects of any previous sacred
     * blessing are reversed ») — reprend au héros qui déclenche les gains de maximum notés sous `cle` : le maximum redescend (jamais
     * sous 1), la valeur courante se borne au nouveau maximum, la note est effacée (une seconde reprise ne reprend rien).
     * ÉCRIT, faute de texte : un SOIN n'est pas repris (le livret ne dit pas comment défaire des points rendus) — seul le maximum
     * l'est, c'est-à-dire ce que le livret nomme « effects » et que la quête peut mesurer.
     */
    private function effetReprendreMaximum(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $cle = (string) ($effet['cle'] ?? '');

        if ($heros === null || $cle === '') {
            return ['body' => 0, 'mind' => 0];
        }

        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        $gain = $drapeaux['_maxima'][$heros->id][$cle] ?? null;

        if (! is_array($gain)) {
            return ['body' => 0, 'mind' => 0, 'nom' => $heros->nom];
        }

        $heros->refresh();
        $body = min((int) ($gain['body'] ?? 0), max(0, (int) $heros->pv_body_max - 1));
        $mind = min((int) ($gain['mind'] ?? 0), max(0, (int) $heros->pv_mind_max - 1));
        $heros->pv_body_max = (int) $heros->pv_body_max - $body;
        $heros->pv_mind_max = (int) $heros->pv_mind_max - $mind;
        $heros->pv_body = min((int) $heros->pv_body, (int) $heros->pv_body_max);
        $heros->pv_mind = min((int) $heros->pv_mind, (int) $heros->pv_mind_max);
        $heros->save();

        unset($drapeaux['_maxima'][$heros->id][$cle]);
        if (($drapeaux['_maxima'][$heros->id] ?? []) === []) {
            unset($drapeaux['_maxima'][$heros->id]);
        }
        $quete->update(['drapeaux' => $drapeaux]);

        return ['nom' => $heros->nom, 'body' => $body, 'mind' => $mind,
            'pv_body_max' => (int) $heros->pv_body_max, 'pv_mind_max' => (int) $heros->pv_mind_max];
    }

    /**
     * Lot E2 (*Jungles of Delthrak*, les cocons) — « one at a time and in order » : l'étape suivante, puis plus rien. Le
     * compteur est en base (`quetes.drapeaux._en_ordre`), sous le repère de la note et l'empreinte de ses étapes (deux suites
     * d'une même note ne se mêlent pas).
     */
    private function effetEnOrdre(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $etapes = array_values((array) ($effet['etapes'] ?? []));
        $cle = $this->repereEnCours.'#'.md5((string) json_encode($etapes));
        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        $rang = (int) ($drapeaux['_en_ordre'][$cle] ?? 0);
        if ($rang >= count($etapes)) {
            return ['etape' => null, 'total' => count($etapes), 'effets' => []];
        }
        $drapeaux['_en_ordre'][$cle] = $rang + 1;
        $quete->update(['drapeaux' => $drapeaux]);

        return ['etape' => $rang + 1, 'total' => count($etapes),
            'effets' => $this->jouerSousEffets($quete, (array) ($etapes[$rang]['alors'] ?? []), $heros)];
    }

    /** Lot E2 (*Jungles of Delthrak*, les cocons) — des Spawnling sur la fiche du héros qui déclenche ; son tour s'arrête. */
    private function effetRejetons(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $etat = $heros === null ? null : $quete->etatsPersonnages()->where('personnage_id', $heros->id)->first();
        if ($etat === null || $etat->tombe || $etat->position_x === null) {
            return ['nombre' => 0, 'jetons' => 0];
        }

        return app(Rejetons::class)->poser($heros, $etat, (int) ($effet['nombre'] ?? 1));
    }

    /** Lot E2 (*Prophecy of Telor*, q. 2 A) — des figures rejoignent la zone hors du plateau (`ReserveHorsPlateau`). */
    private function effetEnReserve(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $reserve = app(ReserveHorsPlateau::class);
        $noms = $reserve->ajouter($quete, (array) ($effet['monstres'] ?? []));

        return ['monstres' => $noms, 'en_attente' => $reserve->figures($quete)->count()];
    }

    /**
     * Lot E2 (*Prophecy of Telor*, q. 7 à 11) — Melar lance un sort d'invocation : la table du sort, la pose au plus près de
     * la case `{x, y}`, sinon du héros qui déclenche (le porteur du talisman). Ni case ni héros sur le plateau : rien ne paraît.
     */
    private function effetInvoquer(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $sort = $this->catalogue->index('sorts_dread')[(string) ($effet['sort'] ?? '')] ?? null;
        $case = isset($effet['x'], $effet['y']) ? ['x' => (int) $effet['x'], 'y' => (int) $effet['y']] : null;

        if ($case === null && $heros !== null) {
            $etat = $quete->etatsPersonnages()->where('personnage_id', $heros->id)->whereNotNull('position_x')->first();
            $case = $etat === null ? null : ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];
        }

        if ($sort === null || $case === null) {
            return ['sort' => $sort?->nom, 'invoques' => []];
        }

        return ['sort' => (string) $sort->nom, ...app(\App\Partie\MoteurDread::class)->invoquerPres($quete, $sort, $case['x'], $case['y'])];
    }

    /** Lot E2 (*Prophecy of Telor*, q. 10 G) — chaque héros de la quête oublie les sorts de Dread qu'une note lui a appris. */
    private function effetOublierSortsDread(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $oublis = [];
        foreach ($this->herosDeLaQuete($quete) as $participant) {
            if (($sorts = app(TalismanDeTelor::class)->oublier($participant)) !== []) {
                $oublis[] = ['nom' => $participant->nom, 'sorts' => $sorts];
            }
        }

        return ['oublis' => $oublis];
    }

    /** Lot E2 (*Prophecy of Telor*, « Gain 1 Mind Point ») — le total d'Esprit du héros qui déclenche bouge. */
    private function effetEsprit(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $points = (int) ($effet['points'] ?? 0);
        if ($heros === null || $points === 0) {
            return ['points' => 0];
        }
        $ecart = app(TalismanDeTelor::class)->esprit($heros, $points);

        return ['nom' => $heros->nom, 'points' => $ecart, 'pv_mind' => (int) $heros->pv_mind, 'pv_mind_max' => (int) $heros->pv_mind_max];
    }

    /** Lot E2 (*Prophecy of Telor*, q. 10 G) — chaque héros revient au total d'Esprit d'avant la campagne. */
    private function effetEspritDOrigine(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $retablis = [];
        foreach ($this->herosDeLaQuete($quete) as $participant) {
            if (app(TalismanDeTelor::class)->retablir($participant)) {
                $retablis[] = ['nom' => $participant->nom, 'pv_mind' => (int) $participant->pv_mind];
            }
        }

        return ['retablis' => $retablis];
    }

    /**
     * Lot E2 (*Prophecy of Telor*, p. 10) — l'objet `slug` devient l'objet `par` chez chaque héros de la quête qui le possède,
     * à la même place (porté, il reste porté) ; les plafonds et les dés de combat suivent (`Equipement`). Une note joue
     * l'histoire : elle n'interroge pas `Equipement::retirable()`, comme `detruire_objet`.
     */
    private function effetRemplacerObjet(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $objets = $this->catalogue->index('objets');
        $de = $objets[(string) ($effet['slug'] ?? '')] ?? null;
        $par = $objets[(string) ($effet['par'] ?? '')] ?? null;
        if (! $de instanceof Objet || ! $par instanceof Objet) {
            return ['remplaces' => []];
        }

        $equipement = app(\App\Partie\Equipement::class);
        $remplaces = [];
        // `du_heros` (lot E4, Dread Moon q. 9 C : « transform one Lunar Charm into lunarium ») : le héros qui déclenche, et UNE
        // seule pièce de son inventaire. Sans cela, chaque porteur de la quête perdrait le sien.
        $seule = ! empty($effet['du_heros']);
        foreach ($seule ? ($heros === null ? [] : [$heros]) : $this->herosDeLaQuete($quete) as $participant) {
            $lignes = $participant->inventaire()->where('objet_id', $de->id);
            if (! $lignes->exists()) {
                continue;
            }
            $unique = $seule ? $lignes->first() : null;
            $equipement->apresChangementDeJauges($participant, fn () => $unique !== null
                ? $unique->update(['objet_id' => $par->id])
                : $participant->inventaire()->where('objet_id', $de->id)->update(['objet_id' => $par->id]));
            $equipement->recalculerCombat($participant->fresh());
            $remplaces[] = $participant->nom;
        }

        return ['objet' => $de->nom, 'par' => $par->nom, 'remplaces' => $remplaces];
    }

    /**
     * Lot E4 (*Rise of the Dread Moon* q. 6 D : « The mummy will crumble to dust ») — les figures désignées tombent, vaincues, sans
     * qu'un héros les frappe : ni prime, ni relèvement, ni attaque. Elles sont comptées comme tombées : la note `mort` (et `morts`,
     * `salle_videe`) les voit, comme la chute d'une figure par un piège. Ce n'est pas `retirer` : une figure qui FUIT ne tombe pas.
     */
    private function effetTomber(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $poses = self::figuresPosees($quete);
        $tombees = [];
        $repere = $this->repereEnCours;
        foreach (array_map('intval', (array) ($effet['monstres'] ?? [])) as $i) {
            $figure = $poses[$i] ?? null;
            if ($figure !== null && $figure->etat === 'actif') {
                $figure->update(['etat' => 'vaincu', 'pv_body' => 0, 'position_x' => null, 'position_y' => null,
                    'habillage' => [...(array) $figure->habillage, 'retire' => true]]);
                $tombees[] = $figure->nomAffiche();
                // Une chute signalée se joue comme les autres notes ; elle peut en déclencher d'autres (`morts`, `salle_videe`).
                $this->signaler($quete->fresh(), MotsClesQuete::MORT, ['monstre' => $i], null);
            }
        }
        $this->repereEnCours = $repere; // une note jouée en cascade ne doit pas changer le repère de celle-ci

        return ['tombees' => $tombees];
    }

    /** Lot E2 (*Prophecy of Telor*, q. 6 C) — le héros qui déclenche avance sur le chemin imposé du total des dés. */
    private function effetAvancerSurChemin(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $marche = $heros === null ? null : app(CheminImpose::class)->avancer($quete, $heros, (int) ($effet['des'] ?? 1));

        return $marche === null ? ['avance' => false] : ['avance' => isset($marche['cases']), 'nom' => $heros->nom, ...$marche];
    }

    /** Lot E2 (*Prophecy of Telor*, q. 5 B) — « all other heroes, regardless of where they are, have been turned into Orcs! » */
    private function effetMetamorphoser(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $monstre = $this->catalogue->index('monstres')[(string) ($effet['en'] ?? '')] ?? null;
        if (! $monstre instanceof \App\Models\Monstre) {
            return ['changes' => []];
        }
        $changes = [];
        foreach ($this->herosDeLaQuete($quete) as $participant) {
            if (! empty($effet['sauf_declencheur']) && $heros !== null && (int) $participant->id === (int) $heros->id) {
                continue;
            }
            if (app(Metamorphose::class)->metamorphoser($participant, $monstre, (int) ($effet['pv_body'] ?? 1))) {
                $changes[] = $participant->nom;
            }
        }

        return ['en' => (string) $monstre->nom_base, 'pv_body' => (int) ($effet['pv_body'] ?? 1), 'changes' => $changes];
    }

    /** Lot E2 (*Prophecy of Telor*, q. 5 D) — chaque héros changé reprend sa forme, à tout son Corps. */
    private function effetRendreForme(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $rendus = [];
        foreach ($this->herosDeLaQuete($quete) as $participant) {
            if (app(Metamorphose::class)->rendre($participant)) {
                $rendus[] = $participant->nom;
            }
        }

        return ['rendus' => $rendus];
    }

    /**
     * Lot E2 (*Prophecy of Telor*, q. 10 G) — « Move each hero one space forward » : chaque héros debout qui se tient sur une
     * case de l'une de ces portes passe sur l'autre case de la porte, si elle est libre ; la salle se découvre, les dés et la
     * magie suivent (salle sans magie). Comme `teleporter`, ce pas ne relance pas les notes.
     */
    private function effetFranchirPortes(Quete $quete, array $effet, ?Personnage $heros): array
    {
        $portes = (array) ($quete->carte?->grille['portes'] ?? []);
        $designees = array_map('intval', (array) ($effet['portes'] ?? []));
        $passes = [];
        foreach ($quete->etatsPersonnages()->where('tombe', false)->whereNotNull('position_x')->with('personnage')->get() as $etat) {
            $ici = ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];
            foreach ($designees as $i) {
                $cases = isset($portes[$i]) ? \App\Partie\Grille::casesPorte($portes[$i]) : [];
                if (! in_array($ici, $cases, true)) {
                    continue;
                }
                $la = $cases[0] === $ici ? $cases[1] : $cases[0];
                if (! FabriqueGrille::pour($quete->fresh())->estTraversable($la['x'], $la['y'])) {
                    break;
                }
                $etat->update(['position_x' => $la['x'], 'position_y' => $la['y']]);
                app(ResolveurTour::class)->revelerSalleEn($quete->fresh(), $la['x'], $la['y'], $etat->personnage);
                app(SalleSansMagie::class)->actualiser($quete->fresh(), $etat->personnage);
                $passes[] = (string) $etat->personnage?->nom;
                break;
            }
        }

        return ['passes' => $passes];
    }

    /**
     * Les héros de la quête (lot E2) : ceux qui ont un état de quête, debout ou à terre.
     *
     * @return list<Personnage>
     */
    private function herosDeLaQuete(Quete $quete): array
    {
        return $quete->etatsPersonnages()->with('personnage')->get()->pluck('personnage')->filter()->values()->all();
    }
}
