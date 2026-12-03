<?php

declare(strict_types=1);

namespace App\Partie\Classique;

use App\Models\Quete;
use App\Partie\FabriqueGrille;
use App\Partie\Grille;
use App\Partie\Salles;

/**
 * LE BROUILLARD DES COULOIRS d'une carte construite (mode classique, décision de René du 2026-11-17 : « respecter le
 * plateau »). Au plateau, on place ce qu'un héros VOIT en regardant le long d'un couloir ; une salle se révèle entière
 * quand sa porte s'ouvre. Ouvrir une porte ne révèle donc plus TOUS les couloirs (la « limite connue » de 2026-11-15) :
 * seulement les cases de couloir qu'un héros a en ligne de vue (`Grille::ligneDeVue()`, murs en arêtes et portes closes
 * compris), cumulées dans `quetes.couloirs_vus` — un état durable, jamais le cache.
 *
 * Point de passage unique de cette mémoire : mise à jour après chaque résolution (`ResolveurTour::resoudre()`) et au
 * départ de la quête ; lue par le brouillard (`EtatGroupe::appliquerBrouillard()`). Une quête sans la colonne (`null` :
 * démarrée avant ce lot, ou générée) garde l'ancien brouillard.
 */
final class CouloirsVus
{
    /** Les cases de couloir déjà vues, `["x,y" => true]`, ou `null` si la quête n'a pas ce brouillard. */
    public function vus(Quete $quete): ?array
    {
        $vus = $quete->couloirs_vus;

        return $quete->estConstruite() && is_array($vus) ? array_fill_keys(array_map('strval', $vus), true) : null;
    }

    /** Ajoute ce que chaque héros sur le plateau voit maintenant. N'écrit que si quelque chose de neuf est vu. */
    public function mettreAJour(Quete $quete): void
    {
        if (! $quete->estConstruite() || $quete->carte === null) {
            return;
        }

        $vus = $this->vus($quete) ?? [];
        $avant = count($vus);
        $heros = $quete->etatsPersonnages()->whereNotNull('position_x')->get(['position_x', 'position_y']);
        $grille = $heros->isNotEmpty() ? FabriqueGrille::pour($quete) : null;

        $salles = [];
        foreach ($heros as $h) {
            $neuf = $this->nouveautesDepuis($quete, (int) $h->position_x, (int) $h->position_y, $grille);
            foreach ($neuf['cases'] as $cle) {
                $vus[$cle] = true;
            }
            array_push($salles, ...$neuf['salles']);
        }

        if (count($vus) !== $avant || $quete->couloirs_vus === null) {
            $quete->update(['couloirs_vus' => array_keys($vus)]);
        }

        // PORTE OUVERTE AU DÉPART (lot E1) : une salle se révèle quand un héros VOIT une case de l'autre côté de la porte — par
        // `ResolveurTour::revelerSalleEn()`, comme une ouverture. Le même calcul que la pause (`nouveautesDepuis()`).
        foreach ($salles as $salle) {
            app(\App\Partie\ResolveurTour::class)->revelerSalleEn($quete->fresh(), $salle['x'], $salle['y']);
        }
    }

    /**
     * CE QU'UNE CASE, VUE DE LÀ, AJOUTE AU BROUILLARD (lot E4, remarque 2, suite, 2026-12-03). Lecture seule : c'est LE calcul
     * que `mettreAJour()` écrit, appliqué à UNE case. La pause d'un pas (`premierPasRevelant()`) le lit avant d'écrire quoi que
     * ce soit — un seul point de passage, jamais deux calculs qui pourraient diverger.
     *
     * - `cases` : les cases « x,y » de couloir qu'on voit d'ici et qu'aucun héros n'a encore vues ;
     * - `salles` : les salles non découvertes que la vue atteint d'ici par une porte OUVERTE AU DÉPART — `salle` (index),
     *   et la case `x`, `y` de la salle qui se voit (`ResolveurTour::revelerSalleEn()` la prend pour la révéler).
     *
     * @param  ?Grille  $grille  la grille de la carte (`FabriqueGrille::pour()`), à passer quand l'appelant en boucle
     * @return array{cases: list<string>, salles: list<array{salle: int, x: int, y: int}>}
     */
    public function nouveautesDepuis(Quete $quete, int $x, int $y, ?Grille $grille = null): array
    {
        $rien = ['cases' => [], 'salles' => []];
        if (! $quete->estConstruite() || $quete->carte === null) {
            return $rien;
        }

        $vus = $this->vus($quete) ?? [];
        $grilleCarte = (array) $quete->carte->grille;
        $cases = (array) ($grilleCarte['cases'] ?? []);
        $salles = (array) ($grilleCarte['salles'] ?? []);
        $grille ??= FabriqueGrille::pour($quete);

        $cases_neuves = [];
        foreach ($cases as $cy => $ligne) {
            foreach ((array) $ligne as $cx => $case) {
                $cle = "{$cx},{$cy}";
                if ($case === 'm' || isset($vus[$cle]) || Salles::indexDe($salles, (int) $cx, (int) $cy) !== null) {
                    continue;
                }
                if ($grille->ligneDeVue($x, $y, (int) $cx, (int) $cy)) {
                    $cases_neuves[] = $cle;
                }
            }
        }

        $decouvertes = $quete->sallesDecouvertes();
        $portes = array_filter((array) ($grilleCarte['portes'] ?? []), fn ($p) => ! empty($p['ouverte_au_depart']));
        $salles_neuves = [];
        foreach ($portes as $porte) {
            foreach ([['x' => (int) $porte['x'], 'y' => (int) $porte['y']], CarteConstruite::caseDehors($porte)] as $c) {
                $salle = Salles::indexDe($salles, $c['x'], $c['y']);
                if ($salle === null || in_array($salle, $decouvertes, true)) {
                    continue;
                }
                if ($grille->ligneDeVue($x, $y, $c['x'], $c['y'])) {
                    $salles_neuves[$salle] = ['salle' => $salle, 'x' => $c['x'], 'y' => $c['y']];
                }
            }
        }

        return ['cases' => $cases_neuves, 'salles' => array_values($salles_neuves)];
    }

    /**
     * LA PAUSE À LA RÉVÉLATION (lot E4, remarque 2, suite, 2026-12-03) : le PREMIER pas du trajet qui fait voir une zone neuve —
     * un couloir, ou une salle que la vue atteint par une porte ouverte au départ. Rend son rang dans le trajet, et ce qu'il
     * découvre. `null` si aucun pas ne découvre rien, ou si la zone neuve n'arrive qu'à l'arrivée : celle-ci n'est pas une pause,
     * le héros s'y arrête de toute façon. Lecture seule : rien n'est écrit ici.
     *
     * @param  list<array{x: int, y: int}>  $chemin  les cases du trajet, arrivée incluse
     * @return array{rang: int, x: int, y: int, cases_couloir: int, salles: list<int>}|null
     */
    public function premierPasRevelant(Quete $quete, array $chemin): ?array
    {
        if (! $quete->estConstruite() || $quete->carte === null || count($chemin) < 2) {
            return null;
        }

        $grille = FabriqueGrille::pour($quete);
        foreach (array_slice($chemin, 0, -1) as $rang => $case) {
            $neuf = $this->nouveautesDepuis($quete, (int) $case['x'], (int) $case['y'], $grille);
            if ($neuf['cases'] !== [] || $neuf['salles'] !== []) {
                return [
                    'rang' => $rang,
                    'x' => (int) $case['x'],
                    'y' => (int) $case['y'],
                    'cases_couloir' => count($neuf['cases']),
                    'salles' => array_column($neuf['salles'], 'salle'),
                ];
            }
        }

        return null;
    }
}
