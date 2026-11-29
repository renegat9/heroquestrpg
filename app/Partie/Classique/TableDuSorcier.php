<?php

declare(strict_types=1);

namespace App\Partie\Classique;

use App\Models\Carte;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\MoteurMobilier;
use App\Partie\MoteurSorts;

/**
 * LA TABLE DU SORCIER — lot E4, *Rise of the Dread Moon* p. 3 (règles générales) : « The table can represent one of the many
 * shrines to the moon that the elves maintain. If a hero is playing as the Elf or has a Lunar Charm, they can restore 1 lost
 * Body Point and 1 lost Mind Point if they search a room that contains a sorcerer's table for treasure (in addition to any
 * other effects of searching). »
 *
 * Décisions écrites :
 * - **un réglage de quête, pas un changement du meuble** : `regles.tables_du_sorcier: true`. Le meuble « Table du sorcier » reste
 *   ce qu'il est pour le RPG (`fouillable: false`, aucun effet) ; la règle ne vaut que dans une quête construite qui la demande ;
 * - **qui** : le héros qui fouille le trésor — « they search » —, s'il est elfe (`MoteurSorts::CLASSE_ELFIQUE`) OU s'il porte le
 *   Charme lunaire (`PorteurObjet`). Un héros qui ne remplit ni l'un ni l'autre ne soigne pas ;
 * - **combien** : 1 Corps et 1 Esprit, jamais au-delà du maximum (`effetSoigner`, le même calcul que `soigner` d'une note) ;
 * - **quand** : à CHAQUE fouille du trésor d'une salle qui contient la table, par un héros qualifié — la fouille est, elle,
 *   une fois par héros et par salle (`Quete::aFouille()`). C'est « in addition to any other effects of searching » : la
 *   carte, la note ou le coffre se jouent comme d'habitude, et ce soin vient en plus. Une note sur la fouille la REMPLACERAIT
 *   (`NotesDeQuete::attend()`), d'où ce point de passage distinct ;
 * - **annoncé** : le soin passe par `NotesDeQuete::jouerEffets()`, annoncé au fil comme une note (repère `table_du_sorcier`).
 */
final class TableDuSorcier
{
    /** Le Charme lunaire — l'objet que la règle nomme (`ObjetSeeder`, « Charme lunaire »). */
    public const CHARME = 'charme-lunaire';

    public const REPERE = 'table_du_sorcier';

    /**
     * La fouille du trésor de `$salle` par `$heros` est-elle une fouille qui soigne à la table ? Si oui, le soin est joué et rendu
     * (le payload `note_de_quete`) ; sinon `null`.
     *
     * @return array<string, mixed>|null
     */
    public function fouille(Quete $quete, Personnage $heros, int $salle): ?array
    {
        if (! $quete->estConstruite() || data_get($quete->documentConstruit(), 'regles.tables_du_sorcier') !== true) {
            return null;
        }
        $carte = $quete->carte;
        if (! $carte instanceof Carte || ! app(MoteurMobilier::class)->salleContientType($carte, $salle, 'Table du sorcier')) {
            return null;
        }
        if ($heros->classe !== MoteurSorts::CLASSE_ELFIQUE && ! PorteurObjet::porte($heros, self::CHARME)) {
            return null;
        }

        return app(NotesDeQuete::class)->jouerEffets($quete, [['effet' => 'soigner', 'body' => 1, 'mind' => 1]], self::REPERE, $heros, 'fouille_tresor');
    }
}
