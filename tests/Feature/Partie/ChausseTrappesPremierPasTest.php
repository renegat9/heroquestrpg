<?php

declare(strict_types=1);

use App\Partie\ResolveurTour;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\CompetenceSeeder;
use Database\Seeders\ConditionSeeder;
use Database\Seeders\GabaritQueteSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\SortSeeder;
use Database\Seeders\TuileSeeder;
use Illuminate\Support\Facades\Http;

/*
 * CHAUSSE-TRAPPES AU PREMIER PAS (RPG et arène, René, 2026-11-29) — « If a creature moves onto a caltrops tile, they roll one
 * combat die. If it lands on a white shield, they may continue their movement. On any other roll result, their movement ends. »
 *
 * Le trajet d'un HÉROS ne contient pas sa case de départ : sa première case est la première FRANCHIE. L'ancienne garde
 * « index 0 » la sautait, et un héros dont le premier pas tombait sur une chausse-trappe passait sans jet. Trouvé au lot E4
 * (classique), corrigé partout sur décision de René.
 */

beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, CompetenceSeeder::class, MonstreSeeder::class,
        TuileSeeder::class, GabaritQueteSeeder::class, PiegeSeeder::class, ObjetSeeder::class,
        SortSeeder::class, ConditionSeeder::class, MobilierSeeder::class]);
    $this->ctx = demarrerQueteAvecMonstre('Gobelin');
    $this->methode = new ReflectionMethod(ResolveurTour::class, 'tronquerSurChausseTrappes');
    $this->depart = ['x' => (int) $this->ctx['etatHeros']->position_x, 'y' => (int) $this->ctx['etatHeros']->position_y];
    $this->piegee = ['x' => $this->depart['x'] + 1, 'y' => $this->depart['y']];

    $carte = $this->ctx['quete']->carte;
    $grille = $carte->grille;
    $grille['chausse_trappes'] = [$this->piegee];
    $carte->update(['grille' => $grille]);
    $this->quete = $this->ctx['quete']->fresh()->load('carte');
});

it('le premier pas d\'un héros sur une chausse-trappe lance le dé : tout sauf le bouclier blanc l\'arrête là', function () {
    $chemin = [$this->piegee, ['x' => $this->depart['x'] + 2, 'y' => $this->depart['y']]];

    desFiges(array_fill(0, 10, 1)); // 1 = crâne : pas un bouclier blanc
    expect($this->methode->invoke(app(ResolveurTour::class), $this->quete, $chemin, $this->ctx['heros']))->toBe([$this->piegee]);
});

it('un pas d\'une seule case sur une chausse-trappe compte aussi', function () {
    desFiges(array_fill(0, 10, 1));
    expect($this->methode->invoke(app(ResolveurTour::class), $this->quete, [$this->piegee], $this->ctx['heros']))->toBe([$this->piegee]);
});

it('le trajet d\'un monstre commence par sa case de départ : posé SUR la tuile, il ne se piège pas en repartant', function () {
    $instance = $this->ctx['instance'];
    $chemin = [$this->piegee, ['x' => $this->depart['x'] + 2, 'y' => $this->depart['y']]];

    desFiges(array_fill(0, 10, 1));
    expect($this->methode->invoke(app(ResolveurTour::class), $this->quete, $chemin, null, $instance))->toHaveCount(2);
});
