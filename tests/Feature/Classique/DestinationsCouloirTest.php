<?php

declare(strict_types=1);

use App\Jobs\GenererMenu;
use App\Models\EtatPersonnageQuete;
use App\Models\Groupe;
use App\Models\InstanceMonstre;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CouloirsVus;
use App\Partie\MoteurPortes;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LA LISTE PUBLIÉE EST LA LISTE BLANCHE (lot E4, remarque 2, 2026-11-29). Dans un couloir d'une quête construite, la liste
 * `se_deplacer.parametres.destinations` et le résolveur passent par le MÊME calcul (`DeplacementHeros::destinations()`,
 * `figureParmi()`). Deux garde-fous :
 *  1. à état identique, chaque case du plateau est acceptée si et seulement si elle est listée ;
 *  2. après un pas réel, la liste recalculée reste la liste blanche : aucune case hors liste n'est acceptée.
 * Le brouillard des couloirs grandit à chaque pas (`couloirs_vus`) : une liste lue AVANT un pas ne vaut plus après.
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class]);
});

/** Une partie de la première quête, la porte nord de `entree` ouverte, les monstres tombés. @return array{code: string, alice: \App\Auth\JoueurAuthentifiable, groupe: Groupe, quete: Quete, etat: EtatPersonnageQuete} */
function partieCouloir(object $test): array
{
    app(CampagnesConstruites::class)->enregistrer(DocumentExemple::campagne());
    $alice = connecterJoueur('alice');
    $heros = Personnage::create([
        'joueur_id' => $alice->id, 'nom' => 'Albrecht', 'classe' => 'barbare', 'niveau' => 1,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    $code = $test->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $heros->id])
        ->assertCreated()->json('groupe.identifiant');
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();
    $test->postJson("/api/groupes/{$code}/quetes")->assertCreated();
    $quete = Quete::findOrFail($groupe->refresh()->quete_courante_id);
    InstanceMonstre::where('quete_id', $quete->id)->update(['etat' => 'vaincu']);

    $index = collect($quete->carte->grille['portes'])->search(fn ($p) => (int) $p['x'] === 3 && in_array([(int) $p['y'], $p['cote']], [[1, 's'], [2, 'n']], true));
    app(MoteurPortes::class)->ouvrir($groupe, $quete->carte, (int) $index, 'test');

    $etat = EtatPersonnageQuete::where('quete_id', $quete->id)->where('personnage_id', $heros->id)->firstOrFail();

    return compact('code', 'alice', 'groupe', 'quete', 'etat');
}

it('à état identique, chaque case du plateau est acceptée si et seulement si la liste la publie (couloir, du point (3, 1))', function () {
    ['code' => $code, 'alice' => $alice, 'groupe' => $groupe, 'quete' => $quete, 'etat' => $etat] = partieCouloir($this);

    $poser = function (int $x, int $y) use ($etat, $quete, $alice, $groupe): void {
        EtatPersonnageQuete::whereKey($etat->id)->update([
            'position_x' => $x, 'position_y' => $y, 'deplacement_restant' => null, 'deplacement_tour' => null,
            'detail_deplacement_tour' => null, 'a_deplace' => false, 'a_joue' => false, 'a_agi' => false, 'tombe' => false,
        ]);
        app(CouloirsVus::class)->mettreAJour($quete->refresh());
        Cache::forget(GenererMenu::cleMenu($groupe->id, $alice->id));
    };

    $incoherences = [];

    // Une liste FRAÎCHE par case : un essai accepté fait avancer la carte, et une liste ancienne ne dit plus rien.
    foreach (range(0, 9) as $y) {
        foreach (range(0, 9) as $x) {
            if ($x === 3 && $y === 1) {
                continue;
            }
            $poser(3, 1);
            $menu = $this->actingAs($alice, 'joueur')->getJson("/api/groupes/{$code}/menu")->assertOk()->json('menu.options');
            $publiees = collect(collect($menu)->firstWhere('id', 'se_deplacer')['parametres']['destinations'] ?? [])
                ->map(fn ($d) => "{$d['x']},{$d['y']}");
            $reponse = $this->actingAs($alice, 'joueur')->postJson("/api/groupes/{$code}/choix", [
                'option_id' => 'se_deplacer', 'parametres' => ['x' => $x, 'y' => $y],
            ]);
            $acceptee = $reponse->status() === 202;
            $publiee = $publiees->contains("{$x},{$y}");
            if ($acceptee !== $publiee) {
                $incoherences[] = "({$x},{$y}) publiée=".($publiee ? 'oui' : 'non').' acceptée='.($acceptee ? 'oui' : 'non');
            }
        }
    }

    expect($incoherences)->toBe([]);
});

it('après un pas réel, aucune case hors de la liste publiée n\'est acceptée (le brouillard a grandi, la liste aussi)', function () {
    ['code' => $code, 'alice' => $alice, 'groupe' => $groupe, 'quete' => $quete, 'etat' => $etat] = partieCouloir($this);

    EtatPersonnageQuete::whereKey($etat->id)->update(['position_x' => 3, 'position_y' => 1, 'deplacement_restant' => null, 'deplacement_tour' => null, 'detail_deplacement_tour' => null, 'a_deplace' => false, 'a_joue' => false, 'a_agi' => false, 'tombe' => false]);
    app(CouloirsVus::class)->mettreAJour($quete->refresh());
    Cache::forget(GenererMenu::cleMenu($groupe->id, $alice->id));

    $this->actingAs($alice, 'joueur')->postJson("/api/groupes/{$code}/choix", ['option_id' => 'se_deplacer', 'parametres' => ['x' => 2, 'y' => 1]])->assertStatus(202);

    // La liste que le menu publie juste après le pas...
    $menu = $this->actingAs($alice, 'joueur')->getJson("/api/groupes/{$code}/menu")->assertOk()->json('menu.options');
    $publiees = collect(collect($menu)->firstWhere('id', 'se_deplacer')['parametres']['destinations'] ?? [])->map(fn ($d) => "{$d['x']},{$d['y']}");

    // ...et aucune autre case n'est acceptée. Rien n'est accepté tant que le résolveur refuse : l'état ne bouge pas.
    $acceptees = [];
    for ($y = 0; $y < 14; $y++) {
        for ($x = 0; $x < 20; $x++) {
            if ($publiees->contains("{$x},{$y}") || ($x === 2 && $y === 1)) {
                continue;
            }
            if ($this->actingAs($alice, 'joueur')->postJson("/api/groupes/{$code}/choix", ['option_id' => 'se_deplacer', 'parametres' => ['x' => $x, 'y' => $y]])->status() === 202) {
                $acceptees[] = "({$x},{$y})";
                break;
            }
        }
    }

    expect($acceptees)->toBe([]);
});
