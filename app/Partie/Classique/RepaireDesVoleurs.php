<?php

declare(strict_types=1);

namespace App\Partie\Classique;

use App\Models\Inventaire;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Salles;

/**
 * LE REPAIRE DES VOLEURS — lot E4, *The Frozen Horror* (F5815). La tuile « Ice Gremlin Treasure Room » (p. 4) : « Ice Gremlins
 * steal anything they can get their cold hands on. Their booty is all stored in this room. » ; quête 10, note K (p. 17) : « If
 * the crystal key was stolen from the heroes by Ice Gremlins, the key will be here and can be reclaimed by the heroes. »
 *
 * `regles.repaire_des_voleurs: {salle: "<id de salle ouverte>", objets?: [slug…]}` — `objets` absent : tout le butin y va ;
 * présent : seuls ces objets (René, 2026-11-29 : « un endroit de retour en cas de disparition d'un objet spécifique »). Sans la règle, un objet volé dont le voleur sort de la vue est perdu
 * pour de bon (`MoteurDread::voler()`, fiche du Gremlin p. 37 : « the Ice Gremlin has escaped with the item ») — et une clé de
 * quête volée rendait la quête impossible à finir. Avec elle :
 * - **l'objet n'est pas perdu, il est ENTREPOSÉ** dans la salle nommée (`quetes.drapeaux._repaire_des_voleurs`, la ligne
 *   d'inventaire telle qu'elle a été volée : charges et améliorations comprises) ; le fil dit où il est parti ;
 * - **on le reprend en fouillant le trésor de cette salle** (« can be reclaimed ») : le héros qui fouille reçoit TOUT ce qui y
 *   est entreposé, EN PLUS de la fouille (carte, note ou coffre se jouent comme d'habitude — même politique que la table du
 *   sorcier). Décision écrite : c'est le fouilleur qui reprend tout, comme le trésor d'une fouille ; le livret ne dit pas
 *   à qui revient chaque objet, et les héros peuvent ensuite se le donner (`DonObjet`) ;
 * - un Gremlin TUÉ avant de sortir de vue rend l'objet à son propriétaire, comme avant (`restituerButinsRecuperes()`).
 * Le mode RPG n'a pas cette règle : rien ne change pour lui (la clé n'existe que dans un document construit).
 */
final class RepaireDesVoleurs
{
    public const DRAPEAU = '_repaire_des_voleurs';

    public const REPERE = 'repaire_des_voleurs';

    /** La salle du repaire de cette quête, ou `null` (pas de règle, ou quête générée). */
    public function salle(Quete $quete): ?string
    {
        if (! $quete->estConstruite()) {
            return null;
        }
        $salle = data_get($quete->documentConstruit(), 'regles.repaire_des_voleurs.salle');

        return is_string($salle) && $salle !== '' ? $salle : null;
    }

    /**
     * L'objet volé `$objetId` revient-il au repaire ? Sans liste `objets`, tout le butin y va (« Their booty is all stored in
     * this room ») ; avec une liste (René, 2026-11-29 : « un endroit de retour en cas de disparition d'un objet spécifique »),
     * seuls les objets nommés y vont — les autres sont perdus, comme sans la règle.
     */
    private function revient(Quete $quete, int $objetId): bool
    {
        $objets = data_get($quete->documentConstruit(), 'regles.repaire_des_voleurs.objets');
        if (! is_array($objets)) {
            return true;
        }
        $nom = Objet::find($objetId)?->nom;

        return $nom !== null && in_array(CatalogueConstructeur::slug($nom), $objets, true);
    }

    /**
     * Le voleur est sorti de vue avec `$vol` (la ligne volée, forme de `MoteurDread::voler()`) : l'entreposer au repaire.
     * Rend la salle du repaire, ou `null` quand la quête n'a pas de repaire (l'objet est alors perdu, comme avant).
     *
     * @param  array<string, mixed>  $vol
     */
    public function entreposer(Quete $quete, array $vol): ?string
    {
        $salle = $this->salle($quete);
        if ($salle === null || ! isset($vol['objet_id']) || ! $this->revient($quete, (int) $vol['objet_id'])) {
            return null;
        }
        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        $drapeaux[self::DRAPEAU] = [...array_values((array) ($drapeaux[self::DRAPEAU] ?? [])), $vol];
        $quete->update(['drapeaux' => $drapeaux]);

        return $salle;
    }

    /**
     * `$heros` fouille le trésor de la salle d'index `$salle` : si c'est le repaire et qu'il y a du butin, tout lui revient.
     * Le retour est annoncé comme une note (repère `repaire_des_voleurs`). `null` : rien à reprendre ici.
     *
     * @return array<string, mixed>|null
     */
    public function fouille(Quete $quete, Personnage $heros, int $salle): ?array
    {
        $repaire = $this->salle($quete);
        if ($repaire === null) {
            return null;
        }
        $piece = (array) data_get($quete->carte?->grille, "salles.{$salle}", []);
        if ($piece === [] || ! Salles::designe($piece, $repaire)) {
            return null;
        }
        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        $butin = array_values((array) ($drapeaux[self::DRAPEAU] ?? []));
        if ($butin === []) {
            return null;
        }
        unset($drapeaux[self::DRAPEAU]);
        $quete->update(['drapeaux' => $drapeaux]);

        $noms = [];
        foreach ($butin as $vol) {
            Inventaire::create([
                'personnage_id' => $heros->id,
                'objet_id' => $vol['objet_id'],
                'emplacement' => $vol['emplacement'] ?? 'sac',
                'quantite' => $vol['quantite'] ?? 1,
                'charges' => $vol['charges'] ?? null,
                'ameliorations' => $vol['ameliorations'] ?? null,
            ]);
            $noms[] = (string) ($vol['objet_nom'] ?? Objet::find($vol['objet_id'])?->nom ?? 'un objet');
        }

        return app(NotesDeQuete::class)->jouerEffets($quete, [[
            'effet' => 'texte',
            'texte' => "{$heros->nom} reprend le butin des voleurs : ".implode(', ', $noms).'.',
        ]], self::REPERE, $heros, 'fouille_tresor');
    }
}
