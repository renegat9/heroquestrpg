<?php

declare(strict_types=1);

namespace App\Partie\Classique;

use App\Models\EtatPersonnageQuete;
use App\Models\Quete;
use App\Partie\FabriqueGrille;

/**
 * LES PASSAGES D'UN PAS — lot E2, *First Light* q. 8 D (FL-Q p. 27) : « A secret door opens in the middle of the bookcase. Heroes
 * may move from a shaded square in one room to the opposite shaded square in the other. This uses one square of their movement
 * roll. There is no line of sight from one room to the next. »
 *
 * `regles.passages: [{a: {x, y}, b: {x, y}, si_drapeau?}]` — deux cases non voisines ; le mur entre elles reste un mur (ni vue ni
 * contact). Le héros debout sur un bout, avec encore un pas de déplacement, a l'option `passage_{k}` (mouvement) : il paraît sur
 * l'autre bout s'il est libre, un pas compté (`ResolveurTour::resoudrePassageDUnPas()`, sur le modèle de l'entrée au donjon).
 * `si_drapeau` : le passage n'existe qu'une fois le drapeau posé (la note qui ouvre la bibliothèque).
 *
 * Lot E4 — LE MIROIR est ce même passage, avec trois clés de plus : `miroir: true` (les deux bouts se dessinent, et se traversent
 * — « Traverser le miroir »), `si_porte: slug` (seul le héros qui porte l'objet passe : Dread Moon q. 7 G, q. 9 C), et
 * `sens_unique: true` (de `a` vers `b` seulement : Mage of the Mirror q. 9 B). Un miroir n'a pas de règle à part : les mêmes
 * lecteurs, le même coût d'un pas, la même revalidation au résolveur. Le contrat : « Les miroirs, le Charme lunaire… (lot E4) ».
 */
final class PassagesDUnPas
{
    /** @return list<array{k: int, de: array{x: int, y: int}, vers: array{x: int, y: int}}> les passages que ce héros peut prendre */
    public function offerts(Quete $quete, EtatPersonnageQuete $etat): array
    {
        if (! $quete->estConstruite() || $etat->tombe || $etat->position_x === null || $etat->a_deplace) {
            return [];
        }
        $ici = ['x' => (int) $etat->position_x, 'y' => (int) $etat->position_y];
        $grille = null;
        $offerts = [];
        foreach ((array) data_get($quete->documentConstruit(), 'regles.passages', []) as $k => $p) {
            if (isset($p['si_drapeau']) && empty(data_get($quete->drapeaux, (string) $p['si_drapeau']))) {
                continue;
            }
            // MIROIR (lot E4, Mage of the Mirror q. 9 B, Dread Moon q. 7 G) : `si_porte` — le héros qui passe porte cet objet.
            if (isset($p['si_porte']) && ! PorteurObjet::porte($etat->personnage, (string) $p['si_porte'])) {
                continue;
            }
            $a = ['x' => (int) $p['a']['x'], 'y' => (int) $p['a']['y']];
            $b = ['x' => (int) $p['b']['x'], 'y' => (int) $p['b']['y']];
            $vers = $ici == $a ? $b : ($ici == $b ? $a : null);
            if ($vers === null) {
                continue;
            }
            // `sens_unique` : on ne passe que de `a` vers `b` (« Heroes cannot return to room B via the mirror », MM q. 9 B).
            if (! empty($p['sens_unique']) && $ici != $a) {
                continue;
            }
            $grille ??= FabriqueGrille::pour($quete, exceptPersonnageId: (int) $etat->personnage_id);
            if ($grille->estTraversable($vers['x'], $vers['y']) && ! $grille->arretInterdit($vers['x'], $vers['y'])) {
                $offerts[] = ['k' => (int) $k, 'de' => $ici, 'vers' => $vers, 'miroir' => ! empty($p['miroir'])];
            }
        }

        return $offerts;
    }

    /**
     * Les cases des MIROIRS de la quête (`miroir: true`), publiées hors brouillard par `EtatGroupe` : `{x, y, sens_unique,
     * exige}` — `exige` est le nom de l'objet que le héros doit porter pour passer (`null` : le passage est ouvert à tous, par
     * un drapeau). Chaque bout d'un miroir est une case : la table la dessine, le résolveur la relit à part.
     *
     * @return list<array{x: int, y: int, sens_unique: bool, exige: string|null}>
     */
    public static function miroirs(Quete $quete): array
    {
        if (! $quete->estConstruite()) {
            return [];
        }
        $catalogue = app(CatalogueConstructeur::class);
        $cases = [];
        foreach ((array) data_get($quete->documentConstruit(), 'regles.passages', []) as $p) {
            if (empty($p['miroir'])) {
                continue;
            }
            $exige = isset($p['si_porte']) ? ($catalogue->index('objets')[(string) $p['si_porte']]->nom ?? (string) $p['si_porte']) : null;
            foreach (['a', 'b'] as $bout) {
                $cases[] = ['x' => (int) $p[$bout]['x'], 'y' => (int) $p[$bout]['y'], 'sens_unique' => ! empty($p['sens_unique']), 'exige' => $exige];
            }
        }

        return $cases;
    }
}
