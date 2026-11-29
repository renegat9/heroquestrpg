<?php

declare(strict_types=1);

namespace App\Engine;

/**
 * VOCABULAIRE FERMÉ de `pieges.effet` — le même garde-fou que `MotsClesMobilier`, `MotsClesTerrain`, `MotsClesDanger`.
 *
 * Jusqu'ici les clés d'effet des pièges n'étaient déclarées NULLE PART : une ligne de `PiegeSeeder` pouvait porter une clé
 * que plus aucun moteur ne lisait, et le catalogue l'aurait acceptée sans un mot. Le registre rend la liste explicite, et
 * le test `MotsClesPiegeTest` la confronte aux lignes RÉELLES DANS LES DEUX SENS : toute clé semée est déclarée ICI avec un
 * lecteur nommé (qui doit exister, et dont le PREMIER lecteur doit LIRE la clé : `data_get`, `effet[]`, `issue[]`), et toute clé déclarée est semée — ou figure dans
 * `SANS_DONNEE` avec sa raison.
 *
 * Ordre maison : vocabulaire → lecteur → test EN JEU → donnée. Une clé ajoutée ici est lue par le lecteur qu'elle nomme,
 * jamais par une copie.
 *
 * `SANS_LECTEUR` est une DETTE NOMMÉE : une clé semée que plus aucun code ne lit. Elle n'est pas supprimée en silence (le
 * retrait d'une valeur déjà en base passe par une migration, et c'est un choix de René, pas une omission). Le test exige
 * qu'elle reste déclarée ici, avec sa raison.
 *
 * @see \App\Partie\MoteurPieges
 */
final class MotsClesPiege
{
    /**
     * Chaque clé d'effet, son ou ses lecteurs (`Classe::méthode()`, joints par ` + `) et ce que la clé fait au joueur.
     *
     * @var array<string, array{lecteur: string, libelle: string}>
     */
    public const VOCABULAIRE = [
        'degats_pv_body' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher() + App\Partie\MoteurPieges::declencherEphemere()',
            'libelle' => 'perd un nombre fixe de PV de Body (la Fosse, l\'Aiguille empoisonnée)',
        ],
        // PONT DE GLACE (*Ice Bridge*, lot 4, 2026-11-13) : le piège de sol peut être couvert par un pont de glace — l'élément
        // est décidé par `MoteurSorts::elementsPontables()` (menu ET résolution), et le pont pose l'état `sous_pont`
        // (`MoteurTerrain::poserPont()`). Clé lue en `data_get` à ce lecteur : la liste blanche des pièges de sol.
        'pontable' => [
            'lecteur' => 'App\Partie\MoteurSorts::elementsPontables()',
            'libelle' => 'peut être couvert par un Pont de Glace (le héros passe dessus sans risque)',
        ],
        'franchissable' => [
            'lecteur' => 'App\Partie\MoteurPieges::estFranchissable()',
            'libelle' => 'se saute par un jet de Body une fois détecté',
        ],
        'des_combat' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher() + App\Partie\MoteurPieges::declencherEphemere()',
            'libelle' => 'lance N dés de combat sans défense ; un crâne = 1 PV de Body',
        ],
        // HACHE BALANCIÈRE (F5815 p. 6, lot E2) : « Until it is disarmed, a Swinging Axe trap affects every hero who steps
        // onto the square » — déclenchée, elle reste armée et connue (`ETAT_DETECTE`), ni trou ni dépensée.
        'reste_arme' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher()',
            'libelle' => 'reste armé et visible après chaque déclenchement, jusqu\'au désamorçage (la Hache balancière)',
        ],
        // STALACTITE et HACHE BALANCIÈRE (F5815 p. 6, René 2026-11-29) : leur texte blesse sans dire « their turn immediately
        // ends » — le héros poursuit sa marche (sauf s'il tombe), et son tour continue.
        'marche_continue' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher() + App\Partie\MoteurPieges::controlerChemin()',
            'libelle' => 'blesse sans arrêter la marche ni finir le tour (la Stalactite, la Hache balancière)',
        ],
        'bloc_permanent' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher()',
            'libelle' => 'devient un bloc permanent (Chute de blocs)',
        ],
        'declencheur' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencherSurCase() + App\Partie\MoteurPieges::jetonsEmbrasementLegaux() + App\Partie\AssembleurCarte::placerPieges()',
            'libelle' => 'nomme la résolution propre au piège : ouverture de trésor, ouverture de porte (armé, il part à l\'ouverture à la main, jamais à la marche), ouragan, embrasement différé',
        ],
        // CHAUSSE-TRAPPES CACHÉES (*Rise of the Dread Moon* p. 3, lot E4) : « do not place a hidden caltrops tile on the board
        // unless a hero moves onto the caltrops square and triggers it ». Posée dans la couche `chausse_trappes` avec `cachee`
        // (`CarteConstruite`), jamais dans `pieges` : c'est `tronquerSurChausseTrappes()` — le point de passage unique d'un pas
        // sur des chausse-trappes — qui la lit, pour les héros seulement.
        'chausse_trappes' => [
            'lecteur' => 'App\Partie\ResolveurTour::tronquerSurChausseTrappes()',
            'libelle' => 'une chausse-trappe cachée : un jet de dé de combat, un bouclier blanc laisse passer, sinon le pas s\'arrête (sans dégât, sans fin de tour), héros seuls',
        ],
        // SOMMEIL DU COFFRE (*Spirit Queen's Torment* p. 7, lot E4) : « a Sleep spell is cast on up to two of the heroes in
        // this room » — le nombre de héros de la salle que le sort touche (`sort_dread`, lu par `CoffresPieges::declencher()`).
        'sort_cibles' => [
            'lecteur' => 'App\Partie\Classique\CoffresPieges::declencher()',
            'libelle' => 'lance son sort de Dread sur jusqu\'à N héros de la salle, et non sur le seul fouilleur (le Sommeil)',
        ],
        'aleatoire' => [
            'lecteur' => 'App\Partie\MoteurPieges::tirerIssueAleatoire()',
            'libelle' => 'tire une branche au d6 entre plusieurs issues (Piège de coffre)',
        ],
        'condition_appliquee' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencherEphemere()',
            'libelle' => 'pose une condition au fouilleur (Empoisonné)',
        ],
        'teleportation' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencherSurCase() + App\Partie\MoteurPieges::declencherTeleportation()',
            'libelle' => 'envoie le héros sur la case jumelle de sa paire',
        ],
        'portee_recul' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencherHurricane()',
            'libelle' => 'repousse le héros d\'au plus N cases (Piège de l\'ouragan)',
        ],
        'des_attaque_zone' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencherZone() + App\Partie\MoteurPieges::explosionsFireburstEnAttente()',
            'libelle' => 'frappe chaque figure d\'une zone avec N dés d\'attaque, défense normale',
        ],
        'zone_lames' => [
            'lecteur' => 'App\Partie\AssembleurCarte::placerLameBalanciere()',
            'libelle' => 'trace la zone relative de la lame balançoire',
        ],
        'desarmage_special' => [
            'lecteur' => 'App\Partie\ResolveurTour::resoudreDesamorcage()',
            'libelle' => 'nomme une procédure de désamorçage propre au piège (lame balançoire : un dé de combat)',
        ],
        'degats_selon_armure' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher()',
            'libelle' => 'les dégâts dépendent de l\'armure portée au moment de la chute (Fosse des ténèbres)',
        ],
        'esquive_sur_bouclier' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher()',
            'libelle' => 'un jet sans crâne n\'a aucune suite : ni dégât, ni arrêt (lianes)',
        ],
        'retient' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher()',
            'libelle' => 'sur un crâne, tient le héros sur sa case par la condition nommée',
        ],
        'type_degat' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher() + App\Partie\MoteurPieges::explosionsFireburstEnAttente()',
            'libelle' => 'nature du dégât, interceptable par MoteurSorts::absorbeDegat()',
        ],
        'mare' => [
            'lecteur' => 'App\Partie\MoteurPieges::estMare()',
            'libelle' => 'reste au sol et se déclenche à chaque pas, sans être un trou (mare d\'acide)',
        ],
        'sort_dread' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencherEphemere() + App\Partie\MoteurDread::lancerSortDePiege()',
            'libelle' => 'lance le sort de Dread NOMMÉ, lu au catalogue : un sort de dégâts sur le fouilleur (Boule de Flammes), un sort de contrôle sur les héros de la salle (Sommeil, `sort_cibles`)',
        ],
        'saut_long' => [
            'lecteur' => 'App\Partie\MoteurFosseLongue::sautsLongs() + App\Partie\MoteurFosseLongue::sautLongLegal()',
            'libelle' => 'se franchit par le bout : un dé de combat, la face nommée réussit, sinon le héros tombe (Fosse longue)',
        ],
        'dans_la_fosse' => [
            'lecteur' => 'App\Partie\MoteurPieges::declencher() + App\Partie\MoteurFosseLongue::malusDesCombat() + App\Partie\MoteurFosseLongue::resoudreSortie()',
            'libelle' => 'la chute RETIENT le héros : il se hisse sur le dé rouge nommé, et lance un dé de combat de moins tant qu\'il y est',
        ],
    ];

    /**
     * Clés semées que plus aucun code ne lit. DETTE NOMMÉE, jamais un oubli : elles restent déclarées (le test les exige
     * semées) et seront retirées par migration quand René l'aura tranché.
     *
     * @var array<string, string>
     */
    public const SANS_LECTEUR = [
        'detection' => 'semée par la Fouille du trésor (`fouille_du_tresor`) dans le Piège de coffre, l\'Aiguille, la Fiole, '
            .'le Poison : aucun lecteur. Le déclenchement est déjà porté par `declencheur: ouverture_tresor`, qui est lu ; '
            .'cette clé ne redit qu\'une seconde fois ce qui est câblé. À retirer par migration si René ne veut rien d\'autre.',
    ];

    /**
     * Clés déclarées mais portées par AUCUNE ligne : rien à lire pour l'instant. Vide : toute clé déclarée est semée.
     *
     * @var array<string, string>
     */
    public const SANS_DONNEE = [];

    /** Une clé est-elle déclarée (lue, ou dette nommée) ? */
    public static function connue(string $cle): bool
    {
        return isset(self::VOCABULAIRE[$cle]) || isset(self::SANS_LECTEUR[$cle]);
    }
}
