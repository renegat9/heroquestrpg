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
use App\Partie\JournalCombat;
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
function partieCouloir(object $test, ?array $campagne = null): array
{
    app(CampagnesConstruites::class)->enregistrer($campagne ?? DocumentExemple::campagne());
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

/*
 * LA PAUSE À LA RÉVÉLATION (lot E4, remarque 2, suite, 2026-12-03). Le pas qui fait voir un couloir neuf arrête la marche sur
 * sa case : le trajet est tronqué comme par un piège, les points restants sont gardés, la liste est recalculée, « continuer »
 * est accepté. Un pas qui ne voit rien de neuf ne s'arrête pas. Plateau : `DocumentExemple`, la porte nord de `entree` ouverte.
 */

/** Le héros posé sur (x, y), le brouillard établi depuis cette case — comme après une résolution (`CouloirsVus`). */
function poseDepuisCase(EtatPersonnageQuete $etat, Quete $quete, int $x, int $y): void
{
    EtatPersonnageQuete::whereKey($etat->id)->update([
        'position_x' => $x, 'position_y' => $y, 'deplacement_restant' => null, 'deplacement_tour' => null,
        'detail_deplacement_tour' => null, 'a_deplace' => false, 'a_joue' => false, 'a_agi' => false, 'tombe' => false,
    ]);
    app(CouloirsVus::class)->mettreAJour($quete->refresh());
}

/** Le menu du héros, rafraîchi : ses options, et les cases qu'il publie pour se déplacer (« x,y »). */
function menuDuHeros(object $test, object $alice, string $code, Groupe $groupe): array
{
    Cache::forget(GenererMenu::cleMenu($groupe->id, $alice->id));
    $options = $test->actingAs($alice, 'joueur')->getJson("/api/groupes/{$code}/menu")->assertOk()->json('menu.options');

    return [
        'options' => $options,
        'cases' => collect(collect($options)->firstWhere('id', 'se_deplacer')['parametres']['destinations'] ?? [])
            ->map(fn ($d) => "{$d['x']},{$d['y']}")->all(),
    ];
}

it('EN JEU (lot E4, remarque 2, suite) : le pas qui fait voir un couloir arrête la marche sur sa case ; les points restent, la liste est recalculée, « continuer » est accepté', function () {
    desFiges(array_fill(0, 60, 6)); // deux dés rouges : 12 points de déplacement
    ['code' => $code, 'alice' => $alice, 'groupe' => $groupe, 'quete' => $quete, 'etat' => $etat] = partieCouloir($this);
    poseDepuisCase($etat, $quete, 3, 2); // dans l'entrée, sous la porte nord : seul ce qui se voit d'ici est connu

    $avant = menuDuHeros($this, $alice, $code, $groupe);
    expect($avant['cases'])->toContain('3,0')->not->toContain('7,0');
    $portee = collect($avant['options'])->firstWhere('id', 'se_deplacer')['parametres']['portee'];

    // Le trajet passe par (3, 1), le premier pas qui découvre le couloir : la marche s'y arrête.
    $resultat = $this->actingAs($alice, 'joueur')->postJson("/api/groupes/{$code}/choix", [
        'option_id' => 'se_deplacer', 'parametres' => ['x' => 3, 'y' => 0],
    ])->assertStatus(202)->json('resultat');

    expect($resultat['vers'])->toBe(['x' => 3, 'y' => 1])
        ->and($resultat['pause_revelation'])->toMatchArray(['x' => 3, 'y' => 1])
        ->and($resultat['pause_revelation']['cases_couloir'])->toBeGreaterThan(0)
        ->and($resultat['deplacement_restant'])->toBe($portee - 1);
    $etat->refresh();
    expect([$etat->position_x, $etat->position_y, $etat->deplacement_restant, (bool) $etat->a_deplace])->toBe([3, 1, $portee - 1, false]);

    $fil = collect(app(JournalCombat::class)->depuisResultat($resultat, 'Albrecht'))->pluck('texte')->join(' | ');
    expect($fil)->toContain('découvre du couloir')->toContain("s'arrête pour regarder");

    // La liste est recalculée sur le nouvel état : (7, 0) est vue maintenant, et le menu propose « Continuer ».
    $apres = menuDuHeros($this, $alice, $code, $groupe);
    expect($apres['cases'])->toContain('7,0');
    expect(collect($apres['options'])->firstWhere('id', 'se_deplacer')['libelle'])->toBe('Continuer à se déplacer');

    $this->actingAs($alice, 'joueur')->postJson("/api/groupes/{$code}/choix", [
        'option_id' => 'se_deplacer', 'parametres' => ['x' => 7, 'y' => 0],
    ])->assertStatus(202);
    $etat->refresh();
    expect([$etat->position_x, $etat->position_y])->toBe([7, 0]);
});

it('un pas qui ne fait voir aucun couloir neuf ne s\'arrête pas : le couloir déjà vu se traverse d\'un trait', function () {
    desFiges(array_fill(0, 60, 6));
    ['code' => $code, 'alice' => $alice, 'groupe' => $groupe, 'quete' => $quete, 'etat' => $etat] = partieCouloir($this);
    poseDepuisCase($etat, $quete, 3, 1); // tout le nord est vu d'ici
    $portee = collect(menuDuHeros($this, $alice, $code, $groupe)['options'])->firstWhere('id', 'se_deplacer')['parametres']['portee'];

    $resultat = $this->actingAs($alice, 'joueur')->postJson("/api/groupes/{$code}/choix", [
        'option_id' => 'se_deplacer', 'parametres' => ['x' => 6, 'y' => 1],
    ])->assertStatus(202)->json('resultat');

    expect($resultat)->not->toHaveKey('pause_revelation')
        ->and($resultat['vers'])->toBe(['x' => 6, 'y' => 1])
        ->and($resultat['deplacement_restant'])->toBe($portee - 3);
});

it('un trajet que la pause arrête AVANT un piège plus loin : le piège ne part pas', function () {
    desFiges(array_fill(0, 60, 6));
    $campagne = DocumentExemple::campagne();
    $campagne['quetes'][0]['pieges'][] = ['slug' => 'fosse', 'x' => 3, 'y' => 0]; // caché, sur la seule suite du trajet
    ['code' => $code, 'alice' => $alice, 'quete' => $quete, 'etat' => $etat] = partieCouloir($this, $campagne);
    poseDepuisCase($etat, $quete, 3, 2);

    $resultat = $this->actingAs($alice, 'joueur')->postJson("/api/groupes/{$code}/choix", [
        'option_id' => 'se_deplacer', 'parametres' => ['x' => 3, 'y' => 0],
    ])->assertStatus(202)->json('resultat');

    expect($resultat['vers'])->toBe(['x' => 3, 'y' => 1])
        ->and($resultat['pause_revelation']['x'])->toBe(3)
        ->and($resultat['pieges_declenches'])->toBe([]);
    $piege = collect($quete->fresh()->carte->grille['pieges'])->first(fn ($p) => (int) $p['x'] === 3 && (int) $p['y'] === 0);
    expect($piege['etat'] ?? null)->toBe('cache');
});
