<?php

declare(strict_types=1);

namespace App\Partie\Fouille;

use App\Models\GabaritQuete;
use App\Models\Groupe;
use App\Models\Inventaire;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Aleatoire\PrngLineaire;
use App\Partie\AssembleurCarte;
use App\Partie\BestiaireGroupe;
use App\Partie\DemarreurQuete;
use App\Partie\Equipement;
use App\Partie\MoteurPortes;

/**
 * Deck de cartes de fouille + coffre à artefact (doc 04 §4/§6, doc 14 §3.2).
 *
 * Reprend le principe du jeu de plateau : fouiller une salle, c'est piocher une
 * carte — or, potion, piège, monstre errant, ou rien. Le deck est **bâti neuf
 * au démarrage de chaque quête** depuis la composition du gabarit, et **pioché**
 * (sans remise, sauf les cartes qui disent de revenir — voir plus bas) : la
 * composition est donc GARANTIE, là où l'ancien tirage
 * (`ceil(d6/6 × total)` sur des poids) n'en donnait qu'une espérance, biaisée
 * dès que le total des poids n'était pas 6.
 *
 * Une carte piochée ne revient pas toujours dans le paquet. Seules celles qui
 * disent « Return this card to the bottom of the deck » (monstre errant, Hazard!)
 * repartent SOUS le paquet ; l'or, les gemmes, les bijoux et les potions sortent
 * du paquet pour le reste de la quête (`SORT_PAR_ISSUE`). Le paquet s'épuise donc
 * de ses trésors, et il ne reste que les errants et les pièges, qui tournent —
 * c'est le plateau. ⚠ Remettre TOUTE carte, comme le faisait l'ancien cycle, faisait
 * revenir l'or et les potions dans la même quête.
 *
 * À part : **le coffre à artefact**. Une salle — la plus profonde — abrite au
 * plus UNE arme unique. Elle ne consomme aucune carte : c'est un bonus net, et
 * le héros qui l'ouvre la reçoit (ce qui règle la question « à qui va l'objet »
 * sans rituel de partage). Sans arme disponible, ce coffre verse `or_coffre`.
 */
final class DeckFouille
{
    /** Les cartes de trésor consommables qu'un coffre d'ARTEFACT ne rend jamais, même en repli (`choisirArtefact()`). */
    public const CARTES_DE_TRESOR_HORS_COFFRE = ['Fiole de soin', "Potion d'aconit"];

    /**
     * LE PAQUET DE TRÉSOR du plateau : 24 cartes (livret 2021, boîte F2847 « Contents » ; First Light G0978 p. 4).
     * RÉPARTITION sourcée le 2026-11-05 par le décompte du paquet First Light de René (`treasures_first_light.txt`,
     * Drive) ; montants sourcés par ses photos (`reference/16_armurerie.md` §7.4 : gemme 35, or 15, or 25, bijoux 50).
     * Aucune quantité ne se change sans source.
     *
     * UNE seule déclaration : les gabarits du générateur (`GabaritQueteSeeder`) et les quêtes construites du mode
     * classique ({@see pourQueteConstruite()}) la lisent tous deux. Elle était recopiée quatre fois dans le seeder.
     *
     * @var array<string, int> type de carte → nombre d'exemplaires
     */
    public const PAQUET_DE_TRESOR = [
        'gemme' => 2,          // 35 po
        'or_25' => 2,
        'or_15' => 2,
        'bijoux' => 2,         // 50 po
        'piege_trou' => 2,
        'piege_fleches' => 2,
        'potion_soin' => 3,
        'potion_heroisme' => 1,
        'potion_force' => 1,
        'potion_defense' => 1,
        'errant' => 6,
    ];

    /** La carte repart SOUS le paquet : « Return this card to the bottom of the deck ». */
    public const REMISE_SOUS_LE_PAQUET = 'remise_sous_le_paquet';

    /** La carte sort du paquet pour le reste de la quête : « Do not return this card to the deck ». */
    public const RETIREE_DU_PAQUET = 'retiree_du_paquet';

    /**
     * LE SORT de chaque carte piochée — une déclaration par TYPE de carte, c'est-à-dire
     * par issue. Liste fermée : `sortDe()` la lit au seul point de passage
     * (`Quete::piocherCarte()`), et `DeckFouilleRetourTest` la tient dans les deux
     * sens contre ce que `construire()` peut réellement produire : aucune issue sans
     * déclaration, aucune déclaration sans issue.
     *
     * Ce qui n'y figure pas, et pourquoi :
     * - `artefact` : le paquet n'en tire jamais — le coffre désigné le rend sans
     *   pioche (`carteCoffre()`). Un artefact qui sortirait d'un paquet serait retiré :
     *   aucune carte d'artefact transcrite ne dit de la remettre (`sortDe()` le fait
     *   par défaut).
     * - les issues des TABLES DE MEUBLE (`MoteurMobilier::tirerButin()`) : elles ne
     *   passent pas par le paquet (`resoudreFouilleMobilier()`, `duDeck: false`).
     *
     * ⚠ Une issue ABSENTE de cette liste sort du paquet (`sortDe()`). C'est le sens
     * sûr : remettre une carte qu'aucune règle ne désigne ferait revenir des errants
     * et des pièges sans que personne l'ait décidé.
     */
    public const SORT_PAR_ISSUE = [
        // Monstre errant (2021 et 2024) : « Return this card to the bottom of the deck ».
        'errant' => self::REMISE_SOUS_LE_PAQUET,

        // Hazard! flèche et fosse (2021 et 2024) : même formule. Les pièges de
        // Wizards of Morcar (Magical Trap, Poison) relèvent de la même famille — le
        // livret : « almost half of the treasure cards contain wandering monsters and
        // hazards » (LR p. 15). ⚠ Leur texte de retour n'est pas transcrit
        // (reference/18 §8) : à confirmer sur la carte.
        'piege' => self::REMISE_SOUS_LE_PAQUET,

        // Or de 15 et de 25, gemme de 35, bijoux de 50 (photos 2021 et 2024) : « Do not
        // return this card to the deck ». Les livrets : l'or et les potions restent au
        // héros jusqu'à la quête suivante (livret 2021, version italienne p. 8 ; First
        // Light p. 10).
        'tresor' => self::RETIREE_DU_PAQUET,

        // Potions de soin, d'héroïsme, de force et de défense (photos 2021 et 2024) :
        // « Do not return ». Morcar, mêmes règles : les potions restent au héros.
        'potion' => self::RETIREE_DU_PAQUET,

        // Trésors-valeurs de Jungles of Delthrak (Emerald Heart, Ancient Dwarven Relic) :
        // une carte qu'on garde, comme l'or. Leur transcription (reference/18, « Treasure
        // and Artifact Reference » p. 50) ne porte aucune ligne de retour.
        'objet' => self::RETIREE_DU_PAQUET,

        // « Rien » n'est pas une carte officielle du paquet de base. Le seul « Nothing! »
        // imprimé (Wizards of Morcar, p. 6, optionnel) n'a aucune ligne de retour, et
        // `cartes()` n'en ajoute que pour compléter un paquet plus petit que le donjon
        // (aucun gabarit n'y arrive). Une carte sans ordre de retour sort du paquet. Le
        // remettre donnerait un « rien » éternel : il ne resterait plus seulement des
        // errants et des pièges, comme au plateau.
        'rien' => self::RETIREE_DU_PAQUET,
    ];

    /**
     * Le sort d'une carte piochée. Une issue absente de `SORT_PAR_ISSUE` sort du
     * paquet : voir la note de la constante.
     *
     * @param  array<string, mixed>  $carte
     */
    public static function sortDe(array $carte): string
    {
        return self::SORT_PAR_ISSUE[(string) ($carte['issue'] ?? '')] ?? self::RETIREE_DU_PAQUET;
    }

    /**
     * L'ORDRE FIXE du Trésor caché (lot B, 2026-10-23), du MEILLEUR au pire : artefact > potion >
     * trésor (par valeur en or) > objet (trésor-valeur, sans or chiffré) > rien > piège > monstre
     * errant. Une issue absente tombe après les autres.
     *
     * ⚠ Déclaré UNE fois, ici : `choisirTresorCache()` et `rangTresorCache()` en sont les seuls lecteurs.
     */
    public const ORDRE_TRESOR_CACHE = ['artefact', 'potion', 'tresor', 'objet', 'rien', 'piege', 'errant'];

    /** Rang d'une carte dans {@see self::ORDRE_TRESOR_CACHE} — plus petit = meilleur. */
    public static function rangTresorCache(array $carte): int
    {
        $rang = array_search((string) ($carte['issue'] ?? 'rien'), self::ORDRE_TRESOR_CACHE, true);

        return $rang === false ? count(self::ORDRE_TRESOR_CACHE) : $rang;
    }

    /**
     * Garde la meilleure de deux cartes tirées pour le Trésor caché, et rend `[gardée, écartée]`.
     *
     * À égalité de rang, le trésor le plus riche en or l'emporte ; à égalité de valeur aussi, c'est
     * la PREMIÈRE tirée qui est gardée — un tirage ne se départage jamais au hasard.
     *
     * @param  array<string, mixed>  $premiere
     * @param  array<string, mixed>  $seconde
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function choisirTresorCache(array $premiere, array $seconde): array
    {
        $rangPremiere = self::rangTresorCache($premiere);
        $rangSeconde = self::rangTresorCache($seconde);

        $gardeLaSeconde = $rangSeconde < $rangPremiere
            || ($rangSeconde === $rangPremiere && (int) ($seconde['or'] ?? 0) > (int) ($premiere['or'] ?? 0));

        return $gardeLaSeconde ? [$seconde, $premiere] : [$premiere, $seconde];
    }

    /**
     * Bâtit le deck, désigne le coffre et lui attribue une arme unique.
     *
     * @param  array<string, mixed>  $carte  grille assemblée (salles, aretes)
     * @param  ?BestiaireGroupe  $bestiaire  thème de bestiaire du groupe
     *         (`DemarreurQuete::BOITES_THEMATIQUES`, auto ou manuel) — dit
     *         LESQUELLES des cartes de trésor propres à une boîte rejoignent
     *         le deck (Wizards of Morcar, lot F/§8, 2026-10-06 : 8 cartes
     *         ajoutées au deck de base, voir `cartesMorcar()`). `null` =
     *         comportement inchangé (deck de base seul) — tous les appelants
     *         antérieurs à ce paramètre continuent de fonctionner à
     *         l'identique.
     * @return array{deck: list<array<string, mixed>>, salle_artefact: int|null, artefact_objet_id: int|null}
     */
    public function construire(GabaritQuete $gabarit, array $carte, Groupe $groupe, int $positionArc, ?BestiaireGroupe $bestiaire = null): array
    {
        // Graine TIRÉE AU SORT (décision de René, 2026-08-05) : la pioche ne
        // doit JAMAIS être reproductible. Elle dérivait de
        // crc32("{identifiant}:{positionArc}:fouille"), donc un même groupe
        // rejouant la même quête — « Recommencer la quête » du menu d'urgence,
        // reprise après TPK — retrouvait le deck dans le MÊME ordre : tout le
        // butin, les pièges et les errants étaient connus d'avance dès la
        // seconde tentative. On rebrasse à chaque partie, reprises comprises
        // (Sauvegarde remélange aussi à la restauration).
        //
        // L'ordre des APPELS au PRNG reste stable — ce n'est plus la
        // reproductibilité qui l'exige, mais la lisibilité : deck, puis salle
        // du coffre, puis arme unique.
        $prng = new PrngLineaire(random_int(0, 0x7FFFFFFF));

        $composition = (array) data_get($gabarit->structure, 'deck_fouille', []);
        $salles = (array) data_get($carte, 'salles', []);
        $nbSalles = count($salles);

        $deck = $prng->melanger($this->cartes($composition, $nbSalles, $bestiaire, $this->sourisDetenue($groupe)));
        // ⚠ QUÊTE À BOSS : le coffre va dans SA salle (René, 2026-09-12 : « quand
        // la mission est de tuer le boss, il faudrait avoir un coffre dans sa
        // salle, contenant trésor ou artefact »).
        //
        // Ce qui l'a motivé, constaté en partie réelle : l'artefact allait dans
        // la salle la plus PROFONDE DU GRAPHE, or l'objectif vise la salle de
        // RENCONTRE FINALE — les deux n'ont aucune raison d'être la même. Sur sa
        // quête 99, l'Anneau de Chaleur dormait en salle 5, seule accessible par
        // un passage secret jamais trouvé, sur une arête d'ARBRE (aucun autre
        // accès). Le groupe a tué son sous-boss en salle 6 et la quête s'est
        // close sur une impasse jamais ouverte. Rien, nulle part, ne disait
        // qu'un artefact existait : ce n'était pas un choix manqué, c'était un
        // choix qu'on ne pouvait pas faire.
        //
        // ⚠ La salle la plus profonde reste le repli — pour les quêtes SANS
        // boss (`atteindre_et_recuperer`), où récompenser l'exploration garde
        // tout son sens. La règle ne remplace pas l'autre, elle la précède.
        $salleArtefact = $this->salleDuBoss($gabarit, $carte) ?? $this->salleLaPlusProfonde($carte, $prng);
        $artefactId = $salleArtefact === null ? null : $this->choisirArtefact($groupe, $prng);

        return [
            'deck' => $deck,
            'salle_artefact' => $salleArtefact,
            'artefact_objet_id' => $artefactId,
            'salles_coffre' => $this->sallesACoffre($carte, $salleArtefact),
        ];
    }

    /**
     * Salles abritant un coffre : la salle-artefact, plus toute salle située
     * DERRIÈRE une porte secrète.
     *
     * Trouver un passage caché ne rapportait rien — juste un raccourci. Le
     * coffre est ce qui paie la fouille. « Derrière » = celle des deux salles
     * de la jonction la plus éloignée du départ — calcul délégué à
     * `AssembleurCarte::sallesDerriereLesPortesSecretes()`, partagé avec la
     * garantie de taille de la salle (`garantirTaillesSallesACoffre()`,
     * appelée AVANT peinture des tuiles) plutôt que dupliqué ici : deux copies
     * d'une profondeur-BFS aussi simple sont ce qui a le plus souvent divergé
     * dans ce projet (`CLAUDE.md`).
     *
     * @param  array<string, mixed>  $carte
     * @return list<int>
     */
    /**
     * MODE CLASSIQUE — le paquet d'une quête CONSTRUITE : les 24 cartes du plateau, mélangées, et rien d'autre.
     * « Sans trésor spécial prévu par le livret de quêtes, on tire une carte du paquet Trésor, mélangé avant chaque
     * quête » (LR p. 14). Le trésor spécial, lui, est une NOTE de la quête (`NotesDeQuete`), pas une carte.
     *
     * Ni coffre à artefact ni salle à coffre : ce sont des inventions du générateur. Les cartes d'extension n'y entrent
     * que si la CAMPAGNE les nomme (`cartes_tresor`, lot E1) : un groupe classique n'a pas de bestiaire de boîte.
     *
     * @return array{deck: list<array<string, mixed>>, salle_artefact: null, artefact_objet_id: null, salles_coffre: list<int>}
     */
    /**
     * Les boîtes dont les cartes de trésor SOURCÉES peuvent rejoindre le paquet d'une campagne construite (lot E1,
     * `campagne.cartes_tresor`) : « Shuffle the treasure cards into the deck » (F9907 p. 4 ; G1504 doc 18 §8). Les six
     * cartes de *The Frozen Horror* et les quatre de *The Mage of the Mirror* n'ont pas de texte dans leur livret
     * (« non trouvé ») : elles n'y sont pas.
     */
    public const BOITES_DE_CARTES = ['jungles_delthrak', 'wizards_of_morcar'];

    /** @param  list<string>  $boites  `campagne.cartes_tresor` */
    public function pourQueteConstruite(array $boites = []): array
    {
        $prng = new PrngLineaire(random_int(0, 0x7FFFFFFF));
        $deck = $this->cartes(['cartes' => self::PAQUET_DE_TRESOR], 0);
        // Lot E1 : les cartes de la boîte, ajoutées comme le thème les ajoute au mode RPG.
        if (in_array('wizards_of_morcar', $boites, true)) {
            $deck = [...$deck, ...$this->cartesMorcar()];
        }
        if (in_array('jungles_delthrak', $boites, true)) {
            $deck = [...$deck, ...$this->cartesDelthrak()];
        }

        return [
            'deck' => $prng->melanger($deck),
            'salle_artefact' => null,
            'artefact_objet_id' => null,
            'salles_coffre' => [],
        ];
    }

    private function sallesACoffre(array $carte, ?int $salleArtefact): array
    {
        $aretes = (array) data_get($carte, 'aretes', []);

        // Jonctions secrètes : une porte NON-mitoyenne en pousse DEUX (une par
        // salle), toutes deux à la même `jonction` — `unique()` ramène ça à
        // une arête par jonction, comme l'attend `sallesDerriereLesPortesSecretes()`.
        $jonctionsSecretes = collect((array) data_get($carte, 'portes', []))
            ->filter(fn (array $p) => ($p['etat'] ?? '') === MoteurPortes::ETAT_SECRETE)
            ->pluck('jonction')
            ->unique();

        $aretesAvecSecrete = [];
        foreach ($aretes as $i => $arete) {
            $aretesAvecSecrete[] = [
                'a' => (int) $arete['a'], 'b' => (int) $arete['b'],
                'secrete' => $jonctionsSecretes->contains($i),
            ];
        }

        $salles = $salleArtefact === null ? [] : [$salleArtefact];
        $salles = [...$salles, ...AssembleurCarte::sallesDerriereLesPortesSecretes($aretesAvecSecrete)];

        // Jamais la salle de départ : on ne cache pas un coffre là où le groupe
        // commence, et une porte secrète y menant en ferait un faux trésor.
        return array_values(array_filter(array_unique($salles), fn (int $s) => $s !== 0));
    }

    /**
     * Profondeur de chaque salle depuis le départ (parcours en largeur sur
     * `carte.aretes`, arbre ET boucles confondus). Utilisé par
     * `salleLaPlusProfonde()` SEUL depuis que `sallesACoffre()` délègue son
     * propre besoin de profondeur à `AssembleurCarte::sallesDerriereLesPortesSecretes()`
     * — un seul calcul, deux consommateurs à des fins différentes.
     *
     * @param  array<string, mixed>  $carte
     * @return array<int, int>
     */
    private function profondeurs(array $carte): array
    {
        $voisins = [];
        foreach ((array) data_get($carte, 'aretes', []) as $arete) {
            $voisins[(int) $arete['a']][] = (int) $arete['b'];
            $voisins[(int) $arete['b']][] = (int) $arete['a'];
        }

        $profondeur = [0 => 0];
        $file = [0];

        while ($file !== []) {
            $courant = array_shift($file);
            foreach ($voisins[$courant] ?? [] as $voisin) {
                if (! isset($profondeur[$voisin])) {
                    $profondeur[$voisin] = $profondeur[$courant] + 1;
                    $file[] = $voisin;
                }
            }
        }

        return $profondeur;
    }

    /**
     * Carte du coffre désigné : l'artefact, ou son repli en or.
     *
     * @return array<string, mixed>
     */
    public function carteCoffre(Quete $quete, ?int $salle = null): array
    {
        // L'ARME UNIQUE est réservée au coffre du fond (la salle-artefact) :
        // c'est la récompense de la progression, pas d'un raccourci trouvé.
        $estArtefact = $salle === null || $quete->estSalleArtefact($salle);
        $objet = $estArtefact && $quete->artefact_objet_id !== null && ! $this->artefactDejaPris($quete)
            ? Objet::find($quete->artefact_objet_id)
            : null;

        if ($objet !== null) {
            return ['issue' => 'artefact', 'objet_id' => $objet->id, 'coffre' => true];
        }

        // Coffre ORDINAIRE (derrière une porte secrète) : une potion une fois
        // sur deux, sinon de l'or. Un coffre ne rend jamais rien — le trouver
        // est déjà l'épreuve.
        if (! $estArtefact) {
            $potions = Objet::query()
                ->whereIn('nom', (array) data_get($quete->gabarit?->structure, 'deck_fouille.potions', []))
                ->orderBy('id')->pluck('id')->all();

            if ($potions !== [] && $salle % 2 === 0) {
                return ['issue' => 'potion', 'objet_id' => $potions[$salle % count($potions)], 'coffre' => true];
            }

            $or = max(1, (int) data_get($quete->gabarit?->structure, 'deck_fouille.or', 30)) * 2;

            return ['issue' => 'tresor', 'or' => $or, 'coffre' => true];
        }

        $or = (int) data_get($quete->gabarit?->structure, 'deck_fouille.or_coffre', 0);

        // Repli du repli : un coffre désigné ne doit jamais être vide, sinon la
        // salle la plus profonde du donjon serait une déception.
        if ($or <= 0) {
            $or = max(1, (int) data_get($quete->gabarit?->structure, 'deck_fouille.or', 30)) * 3;
        }

        return ['issue' => 'tresor', 'or' => $or, 'coffre' => true];
    }

    /**
     * Pioche la carte suivante (son sort : `sortDe()`, appliqué par
     * `Quete::piocherCarte()`). Paquet vide → « rien », signalé par `deck_vide`.
     *
     * Le paquet ne se vide qu'à court de cartes NON remises : l'errant et le piège
     * tournent sans fin. Avec les gabarits actuels (six errants, quatre pièges), il
     * ne se vide donc jamais — le cas ne se rencontre que sur un paquet sans l'un ni
     * l'autre, et il reste géré plutôt que supposé impossible.
     *
     * @return array<string, mixed>
     */
    public function piocher(Quete $quete): array
    {
        return $quete->piocherCarte() ?? ['issue' => 'rien', 'deck_vide' => true];
    }

    /**
     * Développe la composition du gabarit en cartes AUTO-SUFFISANTES : montant
     * d'or et identité de la potion sont figés ici. Piocher devient un simple
     * `array_shift`, sans dé ni relecture du gabarit — et un snapshot restaure
     * exactement le futur de la quête.
     *
     * @param  array<string, mixed>  $composition
     * @return list<array<string, mixed>>
     */
    private function cartes(array $composition, int $nbSalles, ?BestiaireGroupe $bestiaire = null, bool $sourisDetenue = false): array
    {
        $nombres = (array) data_get($composition, 'cartes', []);
        $orDefaut = max(1, (int) data_get($composition, 'or', 25));

        // Montants d'or des cartes du plateau. `tresor` reste le nom d'issue :
        // les journaux des campagnes en cours le portent déjà.
        $montants = ['gemme' => 35, 'or_25' => 25, 'or_15' => 15, 'bijoux' => 50, 'tresor' => $orDefaut];

        // Potions du deck, résolues UNE fois. Absente du catalogue → la carte
        // se rabat sur de l'or plutôt que de disparaître.
        $parNom = fn (string $nom) => Objet::where('nom', $nom)->value('id');
        $potions = [
            // La fiole du deck soigne 1d6 ; la « Potion de soin » du marché
            // rend un montant fixe. Deux objets distincts, à dessein.
            'potion_soin' => $parNom('Fiole de soin'),
            'potion_heroisme' => $parNom("Potion d'héroïsme"),
            'potion_force' => $parNom('Potion de force'),
            'potion_defense' => $parNom('Potion de défense'),
        ];

        $deck = [];

        foreach ($nombres as $type => $nombre) {
            for ($i = 0; $i < (int) $nombre; $i++) {
                $deck[] = $this->carte((string) $type, $montants, $potions, $orDefaut);
            }
        }

        // WIZARDS OF MORCAR (lot F/§8, 2026-10-06) : 8 cartes de trésor
        // AJOUTÉES au deck de base — le THÈME dit si elles rejoignent le
        // deck, aucun gabarit ne les compte (même lecture que
        // `AssembleurCarte::placerTerrains()` pour les tuiles glacées).
        if ($bestiaire?->contient('wizards_of_morcar') ?? false) {
            $deck = [...$deck, ...$this->cartesMorcar()];
        }

        // JUNGLES OF DELTHRAK (chantier A, 2026-10-09) : les deux trésors-valeurs
        // du « Treasure and Artifact Reference » (livret p. 50) — même lecture
        // que Morcar : le THÈME dit s'ils rejoignent le deck, aucun gabarit ne
        // les compte.
        if ($bestiaire?->contient('jungles_delthrak') ?? false) {
            $deck = [...$deck, ...$this->cartesDelthrak()];
        }

        // THE CRYPT OF PERPETUAL DARKNESS (thème allumé le 2026-10-23) : la SOURIS FAMILIÈRE, trouvée en fouillant (quête 2
        // note B ; quête 5 note C) — même patron que Morcar et Delthrak : le THÈME dit si la carte rejoint le deck. Une
        // seule souris au sac à la fois : un groupe qui en porte déjà une ne retombe pas dessus (`$sourisDetenue`).
        if (($bestiaire?->contient('crypte_tenebres') ?? false) && ! $sourisDetenue) {
            $deck = [...$deck, ...$this->cartesCrypte()];
        }

        // Le deck doit rester PLUS GRAND que le nombre de salles : sinon la
        // dernière fouille est déductible (« il ne reste qu'une carte, c'est
        // forcément le piège »). On complète en « rien ».
        while (count($deck) <= $nbSalles) {
            $deck[] = ['issue' => 'rien'];
        }

        return $deck;
    }

    /**
     * Le groupe porte-t-il déjà une souris familière utilisable (`Equipement::ligneSouris()`) ? Lu à la construction du
     * deck : la carte de la souris n'y entre alors pas (une seule souris au sac à la fois).
     */
    private function sourisDetenue(Groupe $groupe): bool
    {
        $equipement = app(Equipement::class);

        return $groupe->personnages()->get()
            ->contains(fn (Personnage $personnage) => $equipement->ligneSouris($personnage) !== null);
    }

    /**
     * La SOURIS FAMILIÈRE (The Crypt of Perpetual Darkness, G1798 quête 2 note B ; quête 5 note C — « a mouse trying to get at
     * an old piece of cheese », « release the mouse … »). Une carte de trésor qui donne l'objet au sac : `issue: objet`, comme
     * les trésors de Delthrak. Absent du catalogue → la carte ne rejoint pas le deck (aucun prix ni or n'est sourcé pour la
     * remplacer, « ⚠ non trouvé »).
     *
     * @return list<array<string, mixed>>
     */
    private function cartesCrypte(): array
    {
        $id = Objet::where('nom', 'Souris familière')->value('id');

        return $id === null ? [] : [['issue' => 'objet', 'objet_id' => $id, 'carte' => 'familiar_mouse']];
    }

    /**
     * Les deux TRÉSORS-VALEURS de Jungles of Delthrak (livret F9907 p. 50) :
     * l'*Emerald Heart of Delthrak* (« can be sold for 75 gold coins ») et
     * l'*Ancient Dwarven Relic* (« worth 50 gold coins »), une carte chacun.
     * Ce sont des OBJETS (`categorie: tresor`) : le héros qui fouille les
     * range dans son sac (`issue: objet`, comme tout butin du catalogue) et le
     * marché les rachète à leur valeur entière (`PhaseMarche::reventePour()`).
     * Absent du catalogue → la carte devient de l'or plutôt que de disparaître.
     *
     * @return list<array<string, mixed>>
     */
    private function cartesDelthrak(): array
    {
        $cartes = [];

        foreach ([
            'Cœur d\'émeraude de Delthrak' => ['carte' => 'emerald_heart_of_delthrak', 'or' => 75],
            'Relique naine ancienne' => ['carte' => 'ancient_dwarven_relic', 'or' => 50],
        ] as $nom => $def) {
            $id = Objet::where('nom', $nom)->value('id');

            $cartes[] = $id === null
                ? ['issue' => 'tresor', 'or' => $def['or'], 'carte' => $def['carte']]
                : ['issue' => 'objet', 'objet_id' => $id, 'carte' => $def['carte']];
        }

        return $cartes;
    }

    /**
     * Les 8 cartes de trésor DE LA BOÎTE (doc 18 §8) — 9 exemplaires,
     * « Magical Trap » en double. ⚠ La 8ᵉ, « Nothing! », n'a PAS de ligne
     * ici : c'est déjà le résultat `rien` que `cartes()` produit par
     * ailleurs (aucune carte neuve à écrire).
     *
     * - **Magical Trap** (×2) référence le piège de SOL « Piège
     *   d'embrasement » par son NOM : « you set off a Fireburst trap » — la
     *   MÊME mésaventure que marcher sur le piège, résolue par
     *   `MoteurPieges::declencherEphemere()` (SANS défense, le tireur seul —
     *   voir la divergence nommée dans `PiegeSeeder`).
     * - **Poison** (×1) référence le piège ÉPHÉMÈRE dédié « Poison ».
     * - Les CINQ potions référencent chacune l'`Objet` seedé par
     *   `ObjetSeeder` sous le même nom — `issue: 'potion'`, même patron que
     *   `potion_soin`/`potion_heroisme` plus haut.
     *
     * @return list<array<string, mixed>>
     */
    private function cartesMorcar(): array
    {
        $potion = fn (string $nom, string $carte) => [
            'issue' => 'potion', 'objet_id' => Objet::where('nom', $nom)->value('id'), 'carte' => $carte,
        ];

        return [
            ['issue' => 'piege', 'piege' => "Piège d'embrasement", 'carte' => 'magical_trap'],
            ['issue' => 'piege', 'piege' => "Piège d'embrasement", 'carte' => 'magical_trap'],
            ['issue' => 'piege', 'piege' => 'Poison', 'carte' => 'poison'],
            $potion("Potion d'alchimie", 'potion_alchimie'),
            $potion('Potion de charme', 'potion_charme'),
            $potion('Potion de prédisposition magique', 'potion_predisposition_magique'),
            $potion('Potion de résistance à la magie', 'potion_resistance_magie'),
            $potion('Potion de résistance au feu', 'potion_resistance_feu'),
        ];
    }

    /**
     * Une carte du deck, AUTO-SUFFISANTE : montant et identité figés ici.
     *
     * @param  array<string, int>  $montants
     * @param  array<string, int|null>  $potions
     * @return array<string, mixed>
     */
    private function carte(string $type, array $montants, array $potions, int $orDefaut): array
    {
        if (isset($montants[$type])) {
            return ['issue' => 'tresor', 'or' => $montants[$type], 'carte' => $type];
        }

        if (array_key_exists($type, $potions)) {
            return $potions[$type] === null
                ? ['issue' => 'tresor', 'or' => $orDefaut]
                : ['issue' => 'potion', 'objet_id' => $potions[$type], 'carte' => $type];
        }

        // Deux pièges distincts au plateau (trou / flèches) : même effet
        // mécanique ici, la variante sert à la narration et au journal.
        if ($type === 'piege_trou' || $type === 'piege_fleches') {
            return ['issue' => 'piege', 'variante' => $type === 'piege_trou' ? 'trou' : 'fleches'];
        }

        return ['issue' => $type];
    }

    /**
     * Salle la plus éloignée du départ dans l'arbre des couloirs — parcours en
     * largeur sur `carte.aretes` depuis la salle 0.
     *
     * C'est le canon HeroQuest : l'artefact récompense la progression. Le tirer
     * au sort le ferait parfois tomber dans la première salle ouverte, au tour
     * 2, avant le moindre combat. Égalité de profondeur tranchée par le PRNG.
     */
    /**
     * Salle de la RENCONTRE FINALE quand l'objectif est d'y abattre quelqu'un
     * (René, 2026-09-12). `spawnsMonstres()` y pose `spawn_monstres[0]`, et
     * `DemarreurQuete` y fait atterrir le boss : c'est donc la DERNIÈRE salle de
     * l'arbre, et la seule dont l'objectif garantisse la visite.
     *
     * ⚠ `null` pour toute autre mission — le coffre retombe alors sur la salle
     * la plus profonde, et l'exploration reste ce qui le paie.
     *
     * ⚠ Jamais trop exiguë pour son Coffre (§2.12 ter) : cette salle utilise
     * TOUJOURS la tuile de thème `boss` (`AssembleurCarte::choisirTuiles()`),
     * dont l'intérieur (28 cases) dépasse largement
     * `AssembleurCarte::CASES_MINIMUM_SALLE_COFFRE` — contrairement à
     * `salleLaPlusProfonde()`, qui pioche parmi les tuiles génériques et doit
     * donc se garder explicitement des deux plus petites.
     */
    private function salleDuBoss(GabaritQuete $gabarit, array $carte): ?int
    {
        $objectif = (string) data_get($gabarit->structure, 'objectif', '');

        if (! in_array($objectif, ['vaincre_sous_boss', 'vaincre_boss_final'], true)) {
            return null;
        }

        $salles = (array) data_get($carte, 'salles', []);

        // ⚠ Même convention que `AssembleurCarte::spawnsMonstres()`, qui
        // commence son round-robin par `$n - 1` « pour que spawn_monstres[0] (le
        // boss côté DemarreurQuete) y atterrisse ». Deux façons de désigner la
        // salle finale divergeraient au premier changement de génération.
        return count($salles) >= 2 ? count($salles) - 1 : null;
    }

    private function salleLaPlusProfonde(array $carte, PrngLineaire $prng): ?int
    {
        $salles = (array) data_get($carte, 'salles', []);

        if (count($salles) < 2) {
            return null; // pas de coffre désigné : toutes les salles piochent
        }

        // Même BFS que `sallesACoffre()` utilisait ici avant sa délégation à
        // `AssembleurCarte::sallesDerriereLesPortesSecretes()` — celle-là
        // repose sur les arêtes SECRÈTES, celle-ci sur la profondeur SEULE :
        // deux besoins différents, un seul calcul de profondeur (`profondeurs()`).
        $profondeur = $this->profondeurs($carte);
        unset($profondeur[0]); // jamais la salle de départ

        if ($profondeur === []) {
            // Arbre absent ou salles isolées : on retombe sur la dernière salle
            // posée, qui est la feuille finale côté assembleur.
            return count($salles) - 1;
        }

        // §2.12 ter EN AMONT (René, 2026-09-18 : « pour les salles coffres, on
        // pourrait limiter les grosseurs de salle possible »). Palier de
        // profondeur par palier, en partant du plus profond : ne retenir que
        // les salles assez grandes pour porter un `Coffre` réel — sinon la
        // fouille de fond paie toujours (`carteCoffre()` ne regarde jamais si
        // un meuble existe), mais aucun meuble ne le montre sur la carte
        // (mesuré avant ce filtre : une partie des 11 renoncements sur 123
        // salles-au-coffre). La PROGRESSION reste le critère premier — on ne
        // redescend d'un palier que si AUCUNE salle du palier courant
        // n'atteint le plancher — la taille ne fait que départager.
        $parProfondeur = [];
        foreach ($profondeur as $salle => $p) {
            $parProfondeur[$p][] = $salle;
        }
        krsort($parProfondeur);

        foreach ($parProfondeur as $candidats) {
            $eligibles = array_values(array_filter(
                $candidats,
                fn (int $s) => AssembleurCarte::interieurSalle($salles[$s] ?? [])
                    >= AssembleurCarte::CASES_MINIMUM_SALLE_COFFRE,
            ));

            if ($eligibles !== []) {
                sort($eligibles);

                return (int) $eligibles[$prng->suivant() % count($eligibles)];
            }
        }

        // Repli EXPLICITE, jamais silencieux (`CLAUDE.md` « withdrawing content
        // is a written choice ») : AUCUNE salle du donjon (départ exclu)
        // n'atteint le plancher — un donjon si petit que même sa salle la plus
        // profonde ne pourrait jamais porter de Coffre réel (non rencontré sur
        // le vivier actuel de tuiles, cf. `AssembleurCarte::garantirTaillesSallesACoffre()`).
        // On revient à la règle d'avant plutôt que de priver la quête de son
        // coffre de fond : la récompense reste due, seul le meuble visuel
        // manquera — exactement ce que `placerMobilier()` renonce déjà à poser
        // dans ce cas.
        $max = max($profondeur);
        $candidats = array_keys($profondeur, $max, true);
        sort($candidats);

        return (int) $candidats[$prng->suivant() % count($candidats)];
    }

    /**
     * L'arme unique de cette quête est-elle DÉJÀ dans les mains du groupe ?
     *
     * L'unicité n'était vérifiée qu'à la CONSTRUCTION du deck (choisirArtefact
     * écarte ce que le groupe possède déjà), donc une seule fois par quête. Or
     * la fouille est passée à « une par héros et par salle » : les deux héros
     * qui fouillent la salle-artefact repartaient chacun avec le MÊME objet
     * unique (constaté en test de jeu 2026-08-05 — Arbalète des Murmures en
     * double dans le même groupe). L'unicité est par GROUPE : au second
     * fouilleur, le coffre verse son or.
     */
    private function artefactDejaPris(Quete $quete): bool
    {
        $idsHeros = $quete->groupe?->personnages()->pluck('personnages.id') ?? collect();

        return Inventaire::query()
            ->whereIn('personnage_id', $idsHeros)
            ->where('objet_id', $quete->artefact_objet_id)
            ->exists();
    }

    /**
     * Un artefact PORTABLE que le GROUPE ne possède pas déjà.
     *
     * Portée volontairement limitée au groupe : deux campagnes parallèles
     * peuvent posséder la même Lame des Esprits, comme deux tablées voisines. On
     * inclut les héros INACTIFS — un personnage au banc garde son artefact
     * dans son inventaire, l'oublier créerait un doublon.
     *
     * Armes ET armures : depuis la conversion du paquet d'artefacts
     * (reference/16 §9), le coffre peut rendre l'Armure de Borin ou un talisman
     * de classe, pas seulement une arme. Un artefact CONSOMMABLE ne vient qu'en
     * repli, quand tout le portable est déjà détenu — un coffre de fin de donjon
     * ne doit pas verser un parchemin à usage unique tant qu'il reste une pièce
     * permanente à donner, mais un parchemin vaut mieux que de l'or.
     *
     * ⚠ **Filtré par `objets.boite`** (René, 2026-09-24) : les Raquettes de
     * Vitesse (*Snowshoes of Speed*, Frozen Horror) ne rendent leur bonus que
     * dans une quête FIGÉE `horreur_des_glaces` (`Equipement::bonusDeplacementActif()`),
     * mais rien n'empêchait ce coffre — la seule arme unique de la quête — de
     * les verser dans une campagne de jungle, où elles ne serviraient plus
     * jamais à rien : l'artefact unique de la quête consommé en butin mort.
     * Même patron que la réservation de classe juste au-dessus : on pose la
     * question COMPLÈTE (« cette boîte est-elle celle de CETTE campagne ? »)
     * plutôt que de deviner depuis le nom de l'objet. `boite = null` reste
     * tirable partout — c'est le cas de la quasi-totalité du catalogue, y
     * compris des artefacts SOURCÉS d'une boîte thématique dont l'effet ne
     * dépend d'aucun mécanisme propre à cette boîte (l'Anneau de Feu vient de
     * Kellar's Keep mais protège d'un dégât de feu que le jeu de BASE inflige
     * déjà) — vérifié carte par carte, jamais supposé depuis la provenance.
     */
    private function choisirArtefact(Groupe $groupe, PrngLineaire $prng): ?int
    {
        $idsHeros = $groupe->personnages()->pluck('personnages.id');

        $possedes = Inventaire::query()->whereIn('personnage_id', $idsHeros)->pluck('objet_id');

        // Auto : la boîte tirée ; manuel : les boîtes cochées (2026-09-28).
        $boitesDuTheme = BestiaireGroupe::duGroupe($groupe)->boites;

        // Un artefact que personne ici ne pourra porter est du BUTIN MORT : un
        // groupe sans elfe perdait son unique artefact de quête sur des
        // Brassards elfiques que personne n'aurait jamais enfilés. Cette règle
        // remplace un test codé en dur sur le seul barbare, et couvre d'un coup
        // tous les artefacts verrouillés — les talismans de classe, le Bâton
        // Ancien, les Bottes elfiques, l'Arc de Vindication.
        //
        // ⚠ On pose la question COMPLÈTE — « au moins un héros actif peut-il
        // équiper cette pièce ? » — au lieu de croiser les tags à la main comme
        // ici jusqu'au 2026-09-04. Le tag n'est qu'un axe sur trois :
        // `objets_autorises` (liste blanche nominative du Moine) REMPLACE le
        // contrôle par tags, et `metallique` est une matière que les tags de
        // poids ne disent pas. Les deux réponses coïncident aujourd'hui par
        // accident de données ; une armure de cuir au catalogue, ou un tag
        // d'armure donné au Druide, et le raccourci se remettait à mentir.
        //
        // ⚠ Le repli « fail open » est porté par `estAccessible()` lui-même :
        // une classe sans maîtrises déclarées porte tout. Une donnée de
        // référence manquante ne doit pas transformer les artefacts en butin
        // mort.
        $actifs = $groupe->personnages()->wherePivot('actif', true)->get();
        $equipement = app(Equipement::class);

        $eligibles = fn (array $categories) => Objet::query()
            ->where('rarete', 'unique')
            ->whereIn('categorie', $categories)
            ->whereNotIn('id', $possedes)
            // Boîté et hors thème → butin mort garanti (Raquettes de Vitesse
            // hors `horreur_des_glaces`) : écarté ici, avant même le filtre de
            // classe, comme `boite = null` reste éligible dans TOUTE campagne.
            ->where(fn ($q) => $q->whereNull('boite')->orWhereIn('boite', $boitesDuTheme))
            ->orderBy('id')
            ->get()
            // Une CARTE DE TRÉSOR sans prix (`effet.hors_marche`) n'est pas un artefact de coffre : les objets de quête du mode
            // classique (Cotte de mailles elfique, Tome du sorcier, huile d'immunité… — lots E3/E4) et les potions des livrets.
            // Sans ce filtre, un coffre RPG sous le thème de leur boîte les donnait (signalé au lot E3, corrigé sur décision de
            // René, 2026-11-29).
            ->reject(fn (Objet $o) => ! empty(((array) $o->effet)['hors_marche'] ?? false))
            ->filter(fn (Objet $o) => $equipement->utilisableParUnDeCesHeros($o, $actifs))
            ->pluck('id')
            ->values()
            ->all();

        $candidats = $eligibles(['arme', 'armure']);

        // REPLI : un artefact consommable (Parchemin de Sorts) plutôt que de
        // l'or quand tout le portable est déjà détenu. La Fiole de soin en est
        // exclue — c'est une carte du deck de TRÉSOR, pas un artefact de coffre,
        // et elle reviendrait sans fin. La Potion d'aconit aussi (carte de trésor
        // de *Mage of the Mirror* q. 7, « Do not return this card to the deck » :
        // signalé au lot E3, retiré sur décision de René, 2026-11-29). L'ordre
        // compte : un coffre de fin de donjon doit rendre une pièce permanente
        // s'il en reste une.
        if ($candidats === []) {
            $candidats = array_values(array_diff(
                $eligibles(['consommable']),
                Objet::whereIn('nom', self::CARTES_DE_TRESOR_HORS_COFFRE)->pluck('id')->all(),
            ));
        }

        if ($candidats === []) {
            return null; // tous déjà trouvés → le coffre versera de l'or
        }

        return (int) $candidats[$prng->suivant() % count($candidats)];
    }
}
