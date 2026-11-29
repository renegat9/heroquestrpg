<?php

declare(strict_types=1);

namespace App\Partie\Classique;

use App\Models\EtatPersonnageQuete;
use App\Models\Inventaire;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Grille;
use App\Partie\Salles;
use Illuminate\Validation\ValidationException;

/**
 * LE REPAIRE DES VOLEURS — lot E4, *The Frozen Horror* (F5815). La tuile « Ice Gremlin Treasure Room » (p. 4) : « Ice Gremlins
 * steal anything they can get their cold hands on. Their booty is all stored in this room. » ; quête 10, note K (p. 17) : « If
 * the crystal key was stolen from the heroes by Ice Gremlins, the key will be here and can be reclaimed by the heroes. »
 *
 * `regles.repaire_des_voleurs: {salle?: "<id de salle ouverte>", objets?: [{slug, x, y}]}` (au moins l'une des deux clés). Sans la
 * règle, un objet volé dont le voleur sort de la vue est perdu pour de bon (`MoteurDread::voler()`, fiche du Gremlin p. 37 : « the
 * Ice Gremlin has escaped with the item ») — et une clé de quête volée rendait la quête impossible à finir. Avec elle :
 * - **un objet clé** (`objets`, René, 2026-11-29 : « il faut qu'on puisse avoir un repère et un repositionnement spécifique pour
 *   des objets clés ») **réapparaît sur SA case** : posé sur le plateau, dessiné sur la carte (`carte.objets_reposes`, hors
 *   brouillard), et un héros sur la case ou à son contact le REPREND pour son action (`reprendre_objet_{k}` — même politique que
 *   les marqueurs fouillables de First Light). L'objet garde ses charges et améliorations ;
 * - **tout autre objet** est ENTREPOSÉ dans la `salle` (« Their booty is all stored in this room ») et revient au héros qui fouille
 *   le trésor de cette salle, EN PLUS de la fouille (décision écrite : le fouilleur reprend tout ; les héros se le donnent ensuite) ;
 *   sans `salle`, il est perdu, comme sans la règle ;
 * - un voleur TUÉ avant de sortir de vue rend l'objet à son propriétaire, comme avant (`restituerButinsRecuperes()`).
 * États durables : `quetes.drapeaux._repaire_des_voleurs` (le butin de la salle) et `._objets_reposes` (les objets clés posés).
 * Le mode RPG n'a pas cette règle : rien ne change pour lui (la clé n'existe que dans un document construit).
 */
final class RepaireDesVoleurs
{
    public const DRAPEAU = '_repaire_des_voleurs';

    public const REPERE = 'repaire_des_voleurs';

    public const REPOSES = '_objets_reposes';

    /** La règle de la quête, ou `null` (pas de règle, ou quête générée). @return array<string, mixed>|null */
    private function regle(Quete $quete): ?array
    {
        if (! $quete->estConstruite()) {
            return null;
        }
        $regle = data_get($quete->documentConstruit(), 'regles.repaire_des_voleurs');

        return is_array($regle) ? $regle : null;
    }

    /** La salle du repaire de cette quête, ou `null`. */
    public function salle(Quete $quete): ?string
    {
        $salle = $this->regle($quete)['salle'] ?? null;

        return is_string($salle) && $salle !== '' ? $salle : null;
    }

    /** La case de retour de l'objet `$objetId`, s'il est un objet clé de la règle. @return array{x: int, y: int}|null */
    private function caseDeRetour(Quete $quete, int $objetId): ?array
    {
        $nom = Objet::find($objetId)?->nom;
        if ($nom === null) {
            return null;
        }
        $slug = CatalogueConstructeur::slug($nom);
        foreach ((array) ($this->regle($quete)['objets'] ?? []) as $o) {
            if (is_array($o) && ($o['slug'] ?? null) === $slug) {
                return ['x' => (int) $o['x'], 'y' => (int) $o['y']];
            }
        }

        return null;
    }

    /**
     * Les objets clés posés sur le plateau, avec leur rang `k` (stable tant qu'ils sont là).
     *
     * @return list<array{k: int, x: int, y: int, nom: string}>
     */
    public function reposes(Quete $quete): array
    {
        if ($this->regle($quete) === null) {
            return [];
        }
        $reposes = [];
        foreach (array_values((array) data_get($quete->drapeaux, self::REPOSES, [])) as $k => $o) {
            $reposes[] = ['k' => $k, 'x' => (int) $o['x'], 'y' => (int) $o['y'], 'nom' => (string) ($o['objet_nom'] ?? 'Objet')];
        }

        return $reposes;
    }

    /** Les objets clés que ce héros peut reprendre : sur leur case ou à son contact. @return list<array{k: int, x: int, y: int, nom: string}> */
    public function aPortee(Quete $quete, EtatPersonnageQuete $etat): array
    {
        if ($etat->tombe || $etat->position_x === null) {
            return [];
        }
        $x = (int) $etat->position_x;
        $y = (int) $etat->position_y;

        return array_values(array_filter($this->reposes($quete), fn (array $o) => ($o['x'] === $x && $o['y'] === $y)
            || Grille::sontAdjacentes($x, $y, $o['x'], $o['y'], carte: $quete->carte)));
    }

    /**
     * L'action « Reprendre » : revalidée (la liste du menu), l'objet revient au héros, intact.
     *
     * @return array<string, mixed> le résultat moteur `objet_repris`
     */
    public function reprendre(Quete $quete, Personnage $heros, EtatPersonnageQuete $etat, int $k): array
    {
        if (! collect($this->aPortee($quete, $etat))->contains(fn (array $o) => $o['k'] === $k)) {
            throw ValidationException::withMessages(['option_id' => 'Rien à reprendre ici.']);
        }
        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        $reposes = array_values((array) ($drapeaux[self::REPOSES] ?? []));
        $vol = $reposes[$k];
        array_splice($reposes, $k, 1);
        if ($reposes === []) {
            unset($drapeaux[self::REPOSES]);
        } else {
            $drapeaux[self::REPOSES] = $reposes;
        }
        $quete->update(['drapeaux' => $drapeaux]);
        $this->rendre($heros, $vol);

        return ['type' => 'objet_repris', 'personnage_id' => (int) $heros->id, 'nom' => (string) $heros->nom,
            'objet' => (string) ($vol['objet_nom'] ?? ''), 'x' => (int) $vol['x'], 'y' => (int) $vol['y']];
    }

    /** @param array<string, mixed> $vol */
    private function rendre(Personnage $heros, array $vol): void
    {
        Inventaire::create([
            'personnage_id' => $heros->id,
            'objet_id' => $vol['objet_id'],
            'emplacement' => $vol['emplacement'] ?? 'sac',
            'quantite' => $vol['quantite'] ?? 1,
            'charges' => $vol['charges'] ?? null,
            'ameliorations' => $vol['ameliorations'] ?? null,
        ]);
    }

    /**
     * Le voleur est sorti de vue avec `$vol` (la ligne volée, forme de `MoteurDread::voler()`) : un objet clé est posé sur sa case,
     * tout autre objet entreposé dans la salle du repaire. Rend où il est parti (`{case: {x, y}}` ou `{salle: id}`), ou `null`
     * quand la quête ne le rattrape pas (l'objet est alors perdu, comme avant).
     *
     * @param  array<string, mixed>  $vol
     * @return array<string, mixed>|null
     */
    public function entreposer(Quete $quete, array $vol): ?array
    {
        if ($this->regle($quete) === null || ! isset($vol['objet_id'])) {
            return null;
        }
        $drapeaux = (array) $quete->relire('drapeaux')->drapeaux;
        if (($case = $this->caseDeRetour($quete, (int) $vol['objet_id'])) !== null) {
            $drapeaux[self::REPOSES] = [...array_values((array) ($drapeaux[self::REPOSES] ?? [])), [...$vol, ...$case]];
            $quete->update(['drapeaux' => $drapeaux]);

            return ['case' => $case];
        }
        if (($salle = $this->salle($quete)) === null) {
            return null;
        }
        $drapeaux[self::DRAPEAU] = [...array_values((array) ($drapeaux[self::DRAPEAU] ?? [])), $vol];
        $quete->update(['drapeaux' => $drapeaux]);

        return ['salle' => $salle];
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
            $this->rendre($heros, $vol);
            $noms[] = (string) ($vol['objet_nom'] ?? Objet::find($vol['objet_id'])?->nom ?? 'un objet');
        }

        return app(NotesDeQuete::class)->jouerEffets($quete, [[
            'effet' => 'texte',
            'texte' => "{$heros->nom} reprend le butin des voleurs : ".implode(', ', $noms).'.',
        ]], self::REPERE, $heros, 'fouille_tresor');
    }
}
