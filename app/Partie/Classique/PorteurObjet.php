<?php

declare(strict_types=1);

namespace App\Partie\Classique;

use App\Models\Personnage;

/**
 * « LE HÉROS PORTE-T-IL CET OBJET ? » — point de passage UNIQUE de toute condition de porteur d'une quête construite (lot E4,
 * 2026-11-28). Lu par `quand.si_porte` / `quand.sauf_porte` (notes), `gestes[].si_porte` (geste), `regles.passages[].si_porte`
 * (miroir), `coffres_pieges[].sauf_porte` (coffre piégé de Dread Moon q. 7 C) et la Table du sorcier.
 *
 * « Porter » = avoir l'objet dans son sac ou en main (`Personnage::inventaire()`), comme `si_porte` depuis le lot E1 : une
 * règle de livret qui dit « wearing a Lunar Charm » et « carrying the Lunar Charm » lit la même chose.
 *
 * Un slug inconnu du catalogue ne porte rien : la validation le refuse avant (`slugCatalogue()`), ce garde-fou ne sert qu'aux
 * données qu'un document écrit avant une migration du catalogue.
 */
final class PorteurObjet
{
    /**
     * Lot E4 (*Spirit Queen's Torment* G0053 q. 6 A : « The two halves fit together and open the locked exit door ») : une
     * LISTE de slugs demande que le héros porte TOUS ces objets — les deux moitiés d'une clé. Un slug seul garde son sens.
     *
     * @param  string|list<string>  $slug
     */
    public static function porte(?Personnage $heros, string|array $slug): bool
    {
        if (is_array($slug)) {
            // Une boucle, pas `array_all()` : PHP 8.3 (platform du projet) ne l'a pas.
            if ($slug === []) {
                return false;
            }
            foreach ($slug as $unSlug) {
                if (! self::porte($heros, (string) $unSlug)) {
                    return false;
                }
            }

            return true;
        }

        if ($heros === null || $slug === '') {
            return false;
        }

        $objet = app(CatalogueConstructeur::class)->index('objets')[$slug] ?? null;

        return $objet !== null && $heros->inventaire()->where('objet_id', $objet->id)->exists();
    }
}
