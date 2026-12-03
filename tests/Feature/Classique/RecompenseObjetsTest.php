<?php

declare(strict_types=1);

use App\Models\Groupe;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\FinDeQueteConstruite;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Classique\DocumentExemple;

/*
 * LA RÉCOMPENSE EN OBJET VA À CELUI QUI PEUT LE PORTER (lot E4, remarque 9, 2026-11-29 ; `recompense.objets`).
 *
 * Règle : la pièce va au PREMIER héros de la quête, dans l'ordre d'initiative, qui PEUT la porter
 * (`Equipement::estAccessible()`) ; s'il n'y en a aucun, au premier — la pièce entre au sac, rien ne se perd.
 * Une option `chacun` les donne tous, comme avant. Avant : toujours au premier, même devant une cotte elfique.
 *
 * Plateau et quête de `DocumentExemple`, INVENTÉS ; la récompense de la quête 1 est seule à compter ici.
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class,
        ObjetSeeder::class]);
});

/** Une partie de la quête 1 avec les héros donnés (ordre = ordre d'initiative), récompense en objets. */
function partieAvecRecompense(array $objets, array $classes): array
{
    $document = DocumentExemple::campagne();
    $document['quetes'][0]['recompense'] = ['or' => 10, 'partage' => 'groupe', 'objets' => $objets];
    app(CampagnesConstruites::class)->enregistrer($document);

    $joueur = connecterJoueur('alice');
    $heros = [];
    foreach ($classes as $i => [$nom, $classe]) {
        $heros[$i] = Personnage::create([
            'joueur_id' => $joueur->id, 'nom' => $nom, 'classe' => $classe, 'niveau' => 1,
            'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 2, 'pv_mind' => 2,
            'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
        ]);
    }

    $code = test()->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => 'campagne-d-essai', 'personnage_id' => $heros[0]->id])
        ->assertCreated()->json('groupe.identifiant');
    $groupe = Groupe::where('identifiant', $code)->firstOrFail();

    foreach (array_slice($heros, 1) as $i => $h) {
        $groupe->personnages()->attach($h->id, ['actif' => true, 'ordre_initiative' => $i + 2]);
    }

    test()->postJson("/api/groupes/{$code}/quetes")->assertCreated();
    $quete = Quete::findOrFail($groupe->refresh()->quete_courante_id);

    return ['groupe' => $groupe, 'quete' => $quete, 'heros' => $heros];
}

/** Le héros porte-t-il la pièce (dans son sac ou son équipement) ? */
function porteLaPiece(Personnage $heros, string $nomObjet): bool
{
    return $heros->fresh()->inventaire()->whereHas('objet', fn ($q) => $q->where('nom', $nomObjet))->exists();
}

it('la cotte elfique va à l\'ELFE même quand le barbare est le premier de l\'initiative', function () {
    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $h] = partieAvecRecompense(
        [['slug' => 'cotte-de-mailles-elfique']],
        [['Albrecht', 'barbare'], ['Ilmare', 'elfe']],
    );

    app(FinDeQueteConstruite::class)->regler($groupe->refresh(), $quete->refresh());

    expect(porteLaPiece($h[1], 'Cotte de mailles elfique'))->toBeTrue()
        ->and(porteLaPiece($h[0], 'Cotte de mailles elfique'))->toBeFalse();
});

it('quand le premier de l\'initiative peut la porter, il la reçoit : la règle ne change rien là où elle ne sert pas', function () {
    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $h] = partieAvecRecompense(
        [['slug' => 'cotte-de-mailles-elfique']],
        [['Ilmare', 'elfe'], ['Albrecht', 'barbare']],
    );

    app(FinDeQueteConstruite::class)->regler($groupe->refresh(), $quete->refresh());

    expect(porteLaPiece($h[0], 'Cotte de mailles elfique'))->toBeTrue()
        ->and(porteLaPiece($h[1], 'Cotte de mailles elfique'))->toBeFalse();
});

it('sans aucun héros qui la puisse porter, la pièce va au premier : elle entre au sac, rien ne se perd', function () {
    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $h] = partieAvecRecompense(
        [['slug' => 'cotte-de-mailles-elfique']],
        [['Albrecht', 'barbare'], ['Brunhilde', 'barbare']],
    );

    app(FinDeQueteConstruite::class)->regler($groupe->refresh(), $quete->refresh());

    expect(porteLaPiece($h[0], 'Cotte de mailles elfique'))->toBeTrue()
        ->and(porteLaPiece($h[1], 'Cotte de mailles elfique'))->toBeFalse();
});

it('l\'option « chacun » donne la pièce à tous, comme avant : le choix du porteur ne s\'applique qu\'à la pièce unique', function () {
    ['groupe' => $groupe, 'quete' => $quete, 'heros' => $h] = partieAvecRecompense(
        [['slug' => 'cotte-de-mailles-elfique', 'chacun' => true]],
        [['Albrecht', 'barbare'], ['Ilmare', 'elfe']],
    );

    app(FinDeQueteConstruite::class)->regler($groupe->refresh(), $quete->refresh());

    expect(porteLaPiece($h[0], 'Cotte de mailles elfique'))->toBeTrue()
        ->and(porteLaPiece($h[1], 'Cotte de mailles elfique'))->toBeTrue();
});
