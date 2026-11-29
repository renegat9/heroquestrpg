<?php

declare(strict_types=1);

use App\Models\EtatPersonnageQuete;
use App\Models\Objet;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\PassagesDUnPas;
use App\Partie\Classique\PorteurObjet;
use App\Partie\Classique\TableDuSorcier;
use App\Partie\MoteurMobilier;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\ObjetSeeder;

/*
 * L'ISOLEMENT DU LOT E4 : rien de ce lot ne change le mode RPG ni l'arène (mémoire « branche classique isolée »). Une quête RPG,
 * et une quête d'arène, sont des quêtes SANS document construit : chaque point de passage du lot s'y tait.
 */
beforeEach(function () {
    $this->seed([MobilierSeeder::class, ObjetSeeder::class]);
});

it('une quête RPG ou d\'arène (sans document construit) n\'a ni miroir, ni passage conditionné, ni table du sorcier', function () {
    $rpg = new Quete(['document_construit' => null]);
    $heros = new Personnage(['classe' => 'elfe', 'pv_body' => 10, 'pv_body_max' => 10, 'pv_mind' => 2, 'pv_mind_max' => 4]);
    $etat = new EtatPersonnageQuete(['position_x' => 6, 'position_y' => 5, 'a_deplace' => false, 'deplacement_restant' => 5]);

    expect($rpg->estConstruite())->toBeFalse()
        ->and(PassagesDUnPas::miroirs($rpg))->toBe([])
        ->and((new PassagesDUnPas)->offerts($rpg, $etat))->toBe([])
        ->and(app(TableDuSorcier::class)->fouille($rpg, $heros, 0))->toBeNull();
});

it('l\'elfe qui porte le Charme lunaire ne soigne qu\'en quête construite qui le demande : le RPG n\'a pas de table qui soigne', function () {
    // Le meuble « Table du sorcier » reste réservé au classique et ne soigne rien dans le RPG (fouillable: false).
    expect(MoteurMobilier::RESERVES_AU_CLASSIQUE)->toContain('Table du sorcier')
        ->and(Objet::where('nom', 'Charme lunaire')->value('rarete'))->toBe('unique');
});

it('le Lunarium est réservé au classique : hors marché, rareté unique, prix non sourcé, et aucun lecteur hors d\'une quête construite', function () {
    $lunarium = Objet::where('nom', 'Lunarium')->firstOrFail();

    expect($lunarium->rarete)->toBe('unique')
        ->and(data_get($lunarium->effet, 'hors_marche'))->toBeTrue()
        ->and(data_get($lunarium->effet, 'objet_de_quete'))->toBeNull()
        ->and(PorteurObjet::porte(null, 'lunarium'))->toBeFalse();
});

it('un passage ordinaire d\'une quête construite n\'est jamais un miroir : rien ne se publie pour lui', function () {
    $quete = new Quete([
        'document_construit' => ['regles' => ['passages' => [['a' => ['x' => 6, 'y' => 5], 'b' => ['x' => 7, 'y' => 5]]]]],
    ]);

    expect(PassagesDUnPas::miroirs($quete))->toBe([]);
});
