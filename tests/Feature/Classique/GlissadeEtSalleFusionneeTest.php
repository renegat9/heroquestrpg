<?php

declare(strict_types=1);

use App\Engine\Des\LanceurDeterministe;
use App\Engine\Des\LanceurDes;
use App\Engine\MotsClesQuete;
use App\Jobs\GenererMenu;
use App\Models\Carte;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\Personnage;
use App\Models\Quete;
use App\Partie\Classique\CampagnesConstruites;
use App\Partie\Classique\CarteConstruite;
use App\Partie\Classique\ValidationCampagne;
use App\Partie\Grille;
use App\Partie\MoteurMobilier;
use App\Partie\Salles;
use Database\Seeders\ClasseHerosSeeder;
use Database\Seeders\MobilierSeeder;
use Database\Seeders\MonstreSeeder;
use Database\Seeders\ObjetSeeder;
use Database\Seeders\PiegeSeeder;
use Database\Seeders\TerrainSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * MODE CLASSIQUE — LE MEUBLE QUI GLISSE (`glisser_meuble`) ET LA SALLE FUSIONNÉE (`regles.salles_fusionnees`), lot E4
 * (2026-11-28). Par les VRAIES routes, sur une quête construite démarrée. Tout est INVENTÉ : aucun contenu de livret.
 *
 *  - un bureau 3×2 posé contre le mur nord d'une salle, et une porte SECRÈTE cachée juste derrière lui : la fouille de la
 *    salle fait glisser le bureau d'une case et révèle la porte, dans la même note ; une case d'arrivée occupée n'en laisse
 *    rien passer, et la note reste armée ;
 *  - deux salles voisines, sans porte entre elles, qui n'en font qu'une : le mur commun disparaît (carte, ligne de vue) et une
 *    note désignée par le nom ABSORBÉ tire quand on fouille la salle fusionnée.
 */
beforeEach(function () {
    Http::fake();
    config(['services.anthropic.api_key' => null, 'services.gemini.api_key' => null]);
    $this->seed([ClasseHerosSeeder::class, ObjetSeeder::class, MobilierSeeder::class, MonstreSeeder::class, PiegeSeeder::class, TerrainSeeder::class]);
});

/**
 * UNE SALLE INVENTÉE, x 2–9, y 2–6. Un bureau 3×2 en (5, 2), collé au mur nord ; sa porte SECRÈTE cachée est en (6, 2), côté n,
 * juste derrière lui. Le gobelin de (9, 6) garde `fin` (il est vaincu au départ : une salle occupée ne se fouille pas).
 *
 * @param  list<array<string, mixed>>  $notes
 * @param  list<array<string, mixed>>  $pieges
 * @return array<string, mixed>
 */
function glissadeDocument(array $notes, array $pieges = []): array
{
    return [
        'format' => 1,
        'slug' => 'essai-glissade',
        'titre' => 'Essai du bureau qui glisse',
        'auteur' => 'Auteur inventé',
        'mention' => 'Mention inventée',
        'prerequis_heros' => ['barbare'],
        'plateau' => ['largeur' => 20, 'hauteur' => 14, 'salles' => [['id' => 'salle', 'x' => 2, 'y' => 2, 'l' => 8, 'h' => 5]]],
        'quetes' => [[
            'slug' => 'bureau-qui-glisse',
            'titre' => 'Le bureau qui glisse',
            'ouverture' => 'Un texte inventé, lu à la table.',
            'monstre_errant' => null,
            'salles_ouvertes' => ['salle'],
            'portes' => [['x' => 6, 'y' => 2, 'cote' => 'n', 'type' => 'secrete', 'cachee' => true]],
            'blocs' => [],
            'mobilier' => [['slug' => 'etabli-dalchimiste', 'x' => 5, 'y' => 2, 'rotation' => 0]],
            'monstres' => [['slug' => 'gobelin', 'x' => 9, 'y' => 6]],
            'pieges' => $pieges,
            'terrain' => [],
            'depart' => ['x' => 2, 'y' => 5],
            'sortie' => null,
            'recompense' => ['or' => 10, 'partage' => 'groupe'],
            'fin' => ['type' => 'vaincre', 'cibles' => [0], 'libelle' => 'Vaincre le gobelin.'],
            'notes' => $notes,
        ]],
    ];
}

/** La note « fouille des portes secrètes de la salle » : le bureau glisse dans `$direction`, puis la porte se révèle. */
function glissadeNote(string $direction = 's'): array
{
    return [
        'repere' => 'A',
        'quand' => ['declencheur' => 'fouille_zone', 'cible' => ['salle' => 'salle']],
        'alors' => [
            ['effet' => 'glisser_meuble', 'mobilier' => 0, 'direction' => $direction],
            ['effet' => 'reveler_porte', 'porte' => 0],
        ],
    ];
}

/** Ouvre un groupe classique sur ce document, démarre la quête, et retire le gobelin. Pose `$t->heros`, `$t->code`, `$t->groupe`, `$t->quete`. */
function glissadeDemarrer(object $t, array $document): void
{
    app(CampagnesConstruites::class)->enregistrer($document);

    $alice = connecterJoueur('alice');
    $t->heros = Personnage::create([
        'joueur_id' => $alice->id, 'nom' => 'Albrecht', 'classe' => 'barbare', 'niveau' => 1, 'or' => 0,
        'attribut_body' => 4, 'attribut_mind' => 2, 'pv_body_max' => 8, 'pv_body' => 8, 'pv_mind_max' => 2, 'pv_mind' => 2,
        'des_attaque' => 3, 'des_defense' => 2, 'deplacement_base' => 4,
    ]);
    $t->code = $t->postJson('/api/classique', ['nom' => 'Les Essayeurs', 'campagne' => $document['slug'], 'personnage_id' => $t->heros->id])
        ->assertCreated()->json('groupe.identifiant');
    $t->postJson("/api/groupes/{$t->code}/quetes")->assertCreated();
    $t->groupe = Groupe::where('identifiant', $t->code)->firstOrFail();
    $t->quete = Quete::findOrFail($t->groupe->quete_courante_id);
    $t->quete->instancesMonstres()->update(['etat' => 'vaincu']);
}

/**
 * Le héros se tient sur (x, y) et FOUILLE. Tous les dés à 1 : un crâne, donc la fouille de zone RÉUSSIT (le Mind du héros
 * tient deux dés ; un crâne suffit, comme dans `PassageSecretEnAreteTest`). Rend la réponse de `choix`.
 */
function glissadeFouiller(object $t, int $x, int $y): \Illuminate\Testing\TestResponse
{
    app()->instance(LanceurDes::class, new LanceurDeterministe(array_fill(0, 40, 1)));
    $t->quete->etatsPersonnages()->where('personnage_id', $t->heros->id)->update(['position_x' => $x, 'position_y' => $y]);
    Cache::forget(GenererMenu::cleDuHeros($t->groupe, $t->heros));

    $options = collect($t->getJson("/api/groupes/{$t->code}/menu")->assertOk()->json('menu.options'))->pluck('id');
    expect($options)->toContain('fouiller');

    return $t->postJson("/api/groupes/{$t->code}/choix", ['option_id' => 'fouiller']);
}

/** Les annonces de notes du fil, dans l'ordre, telles qu'elles ont été jouées. */
function glissadeAnnonces(object $t): array
{
    return Evenement::where('groupe_id', $t->groupe->id)->where('type', 'action')->orderBy('sequence')->get()
        ->filter(fn (Evenement $e) => ($e->payload['type'] ?? null) === 'note_de_quete')
        ->map(fn (Evenement $e) => $e->payload)->values()->all();
}

/** Le premier `mobilier` publié dans une réponse JSON (la carte de la table ou de la manette), où qu'il soit. */
function glissadeMobilierPublie(mixed $json): array
{
    if (! is_array($json)) {
        return [];
    }
    if (isset($json['mobilier']) && is_array($json['mobilier']) && array_is_list($json['mobilier'])) {
        return $json['mobilier'];
    }
    foreach ($json as $valeur) {
        $trouve = glissadeMobilierPublie($valeur);
        if ($trouve !== []) {
            return $trouve;
        }
    }

    return [];
}

// ─── Le glissement : validation ────────────────────────────────────────────────────────────────────────────────────

it('un glissement de meuble est validé : meuble, direction, salle, premier niveau', function () {
    $valider = fn (array $doc): array => app(ValidationCampagne::class)->valider($doc);
    $codes = fn (array $refus): array => array_map(fn (array $r) => $r['chemin'].' '.$r['code'], $refus);

    // Une glissade vers le sud reste dans la salle : aucun refus.
    expect($valider(glissadeDocument([glissadeNote('s')])))->toBe([]);

    // Une direction inconnue est refusée en la nommant.
    $direction = $codes($valider(glissadeDocument([glissadeNote('x')])));
    expect($direction)->toContain('quetes.0.notes.0.alors.0.direction valeur_invalide');

    // Un meuble qui n'existe pas dans la quête : refusé par l'index.
    $inconnu = glissadeDocument([['repere' => 'A', 'quand' => ['declencheur' => 'fouille_zone', 'cible' => ['salle' => 'salle']],
        'alors' => [['effet' => 'glisser_meuble', 'mobilier' => 4, 'direction' => 's']]]]);
    expect($codes($valider($inconnu)))->toContain('quetes.0.notes.0.alors.0.mobilier cible_inconnue');

    // Vers le nord, le bureau sortirait de la salle (la rangée y = 1 est un couloir) : refusé.
    $hors = $codes($valider(glissadeDocument([glissadeNote('n')])));
    expect($hors)->toContain('quetes.0.notes.0.alors.0 mobilier_hors_salle');

    // Une glissade dans un jet n'est pas gardée avant la consommation : refusée au premier niveau.
    $imbriquee = glissadeDocument([['repere' => 'A', 'quand' => ['declencheur' => 'fouille_zone', 'cible' => ['salle' => 'salle']],
        'alors' => [['effet' => 'jet', 'issues' => [['de' => 1, 'a' => 6, 'alors' => [['effet' => 'glisser_meuble', 'mobilier' => 0, 'direction' => 's']]]]]]]]);
    $chemins = collect($valider($imbriquee))->map(fn (array $r) => $r['chemin'].' '.$r['code'])->all();
    expect(collect($chemins)->filter(fn (string $c) => str_contains($c, '.issues.0.') && str_ends_with($c, ' valeur_invalide')))->not->toBeEmpty();
});

it('le « bureau » du livret est l\'établi d\'alchimiste : aucun meuble « Bureau » en doublon', function () {
    // Vérifié à l'image (G1798 p. 15, salle D) : même dessin que l'établi de la légende F2847 p. 33, tourné d'un demi-tour.
    expect(\App\Models\Mobilier::where('nom', 'Bureau')->exists())->toBeFalse()
        ->and(MoteurMobilier::RESERVES_AU_CLASSIQUE)->not->toContain('Bureau');
    $etabli = \App\Models\Mobilier::where('nom', "Établi d'alchimiste")->firstOrFail();
    expect($etabli->largeur)->toBe(3)->and($etabli->hauteur)->toBe(2);
});

it('la position d\'un meuble posé n\'est écrite que par MoteurMobilier : aucune autre couture ne déplace un meuble', function () {
    $ecrivains = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $fichier) {
        if ($fichier->getExtension() !== 'php') {
            continue;
        }
        if (preg_match("/\\['mobilier'\\]\\[[^\\]]*\\]\\['[xy]'\\]\\s*=[^=]/", file_get_contents($fichier->getPathname())) === 1) {
            $ecrivains[] = $fichier->getFilename();
        }
    }

    expect($ecrivains)->toBe(['MoteurMobilier.php']);
});

// ─── Le glissement : en jeu ────────────────────────────────────────────────────────────────────────────────────────

it('fouiller la salle fait glisser le bureau d\'une case et révèle la porte cachée, dans la même note', function () {
    glissadeDemarrer($this, glissadeDocument([glissadeNote('s')]));

    glissadeFouiller($this, 3, 3)->assertStatus(202);

    $carte = $this->quete->carte->fresh();
    expect($carte->grille['mobilier'][0]['y'])->toBe(3)
        ->and($carte->grille['mobilier'][0]['x'])->toBe(5)
        ->and($carte->grille['portes'][0]['revele'] ?? false)->toBeTrue();

    $annonce = glissadeAnnonces($this)[0] ?? null;
    expect($annonce['effets'][0]['effet'] ?? null)->toBe('glisser_meuble')
        ->and($annonce['effets'][0]['glisse'] ?? null)->toBeTrue()
        ->and($annonce['effets'][0]['nom'] ?? null)->toBe("Établi d'alchimiste");

    // La carte publiée montre le bureau à sa nouvelle place (table et manette lisent le même état).
    $publie = glissadeMobilierPublie($this->getJson("/api/groupes/{$this->code}/etat")->assertOk()->json());
    expect($publie)->toHaveCount(1)
        ->and($publie[0]['y'])->toBe(3)
        ->and($publie[0]['nom'])->toBe("Établi d'alchimiste");
});

it('une case d\'arrivée occupée ne laisse rien glisser : la note reste armée et le fil le dit', function () {
    // Un piège sur la case où le bureau voudrait s'arrêter : rien ne bouge, la porte reste cachée.
    glissadeDemarrer($this, glissadeDocument([glissadeNote('s')], [['slug' => 'fosse', 'x' => 6, 'y' => 4]]));

    glissadeFouiller($this, 3, 3)->assertStatus(202);

    $carte = $this->quete->carte->fresh();
    expect($carte->grille['mobilier'][0]['y'])->toBe(2)
        ->and($carte->grille['portes'][0]['revele'] ?? false)->toBeFalse();

    // La note n'est pas consommée : elle reste armée pour la prochaine fouille.
    expect((array) $this->quete->fresh()->notes_jouees)->not->toContain(0);

    $annonce = glissadeAnnonces($this)[0] ?? null;
    expect($annonce['effets'][0]['effet'] ?? null)->toBe('glisser_meuble')
        ->and($annonce['effets'][0]['glisse'] ?? null)->toBeFalse()
        ->and($annonce['effets'][0]['raison'] ?? null)->toBe('case_occupee');
});

it('la glissade ne traverse pas la salle : un meuble ne quitte jamais sa salle, et sa salle ne change pas', function () {
    glissadeDemarrer($this, glissadeDocument([glissadeNote('s')]));
    glissadeFouiller($this, 3, 3)->assertStatus(202);

    // Le bureau reste dans la salle 0, la seule de la quête.
    expect($this->quete->carte->fresh()->grille['mobilier'][0]['salle'])->toBe(0);
});

// ─── La salle fusionnée ────────────────────────────────────────────────────────────────────────────────────────────

/**
 * Deux salles VOISINES SANS porte entre elles (`entree` x 2–6, y 2–5 ; `galerie` x 7–10, y 2–5), une porte vers le couloir
 * du nord (3, 2), et une salle isolée `reserve` qui ne touche à rien. `$regles` et `$notes` s'ajoutent à la première quête.
 *
 * @param  array<string, mixed>  $regles
 * @param  list<array<string, mixed>>  $notes
 * @return array<string, mixed>
 */
function fusionDocument(array $regles = [], array $notes = []): array
{
    return [
        'format' => 1,
        'slug' => 'essai-fusion',
        'titre' => 'Essai de la salle fusionnée',
        'auteur' => 'Auteur inventé',
        'mention' => 'Mention inventée',
        'prerequis_heros' => ['barbare'],
        'plateau' => ['largeur' => 20, 'hauteur' => 14, 'salles' => [
            ['id' => 'entree', 'x' => 2, 'y' => 2, 'l' => 5, 'h' => 4],
            ['id' => 'galerie', 'x' => 7, 'y' => 2, 'l' => 4, 'h' => 4],
            ['id' => 'reserve', 'x' => 14, 'y' => 2, 'l' => 3, 'h' => 3],
        ]],
        'quetes' => [[
            'slug' => 'salle-fusionnee',
            'titre' => 'La salle fusionnée',
            'ouverture' => 'Un texte inventé, lu à la table.',
            'monstre_errant' => null,
            'salles_ouvertes' => ['entree', 'galerie'],
            'portes' => [['x' => 3, 'y' => 2, 'cote' => 'n', 'type' => 'normale']],
            'blocs' => [],
            'mobilier' => [],
            'monstres' => [['slug' => 'gobelin', 'x' => 9, 'y' => 5]],
            'pieges' => [],
            'terrain' => [],
            'depart' => ['x' => 2, 'y' => 4],
            'sortie' => null,
            'recompense' => ['or' => 10, 'partage' => 'groupe'],
            'fin' => ['type' => 'vaincre', 'cibles' => [0], 'libelle' => 'Vaincre le gobelin.'],
            'notes' => $notes,
            ...($regles === [] ? [] : ['regles' => $regles]),
        ]],
    ];
}

it('deux salles fusionnées n\'en font qu\'une : un seul rang, des `parties`, et aucun mur entre elles', function () {
    $document = fusionDocument(['salles_fusionnees' => [['entree', 'galerie']]]);
    $carte = app(CarteConstruite::class)->produire($document, $document['quetes'][0])['carte'];

    expect($carte['salles'])->toHaveCount(1)
        ->and($carte['salles'][0]['id'])->toBe('entree')
        ->and($carte['salles'][0]['fusionnees'])->toBe(['galerie'])
        ->and(Salles::rectangles($carte['salles'][0]))->toHaveCount(2);

    // Toute case des deux salles tombe dans la même salle (un seul index), et la révélation la découvre d'un bloc.
    expect(Salles::indexDe($carte['salles'], 3, 3))->toBe(0)
        ->and(Salles::indexDe($carte['salles'], 8, 3))->toBe(0);

    // Le mur commun (x = 6 | x = 7, lignes 2 à 5) n'existe plus.
    $murCommun = collect($carte['murs'])->filter(fn (array $m) => $m['x'] === 6 && $m['cote'] === 'e' && $m['y'] >= 2 && $m['y'] <= 5);
    expect($murCommun)->toBeEmpty();
});

it('sans fusion, le même plan garde son mur : la ligne de vue traverse la salle fusionnée, pas deux salles séparées', function () {
    $document = fusionDocument(['salles_fusionnees' => [['entree', 'galerie']]]);
    $fusionnee = app(CarteConstruite::class)->produire($document, $document['quetes'][0])['carte'];

    $sansFusion = fusionDocument();
    $separee = app(CarteConstruite::class)->produire($sansFusion, $sansFusion['quetes'][0])['carte'];

    $vue = fn (array $grille) => Grille::depuisCarte(new Carte(['grille' => $grille]))->ligneDeVue(4, 3, 8, 3);

    expect($vue($fusionnee))->toBeTrue()
        ->and($vue($separee))->toBeFalse();
});

it('une fusion se valide : deux salles voisines, ouvertes, sans porte entre elles, et une seule fusion par salle', function () {
    $refus = fn (array $regles): array => array_map(
        fn (array $r) => $r['chemin'].' '.$r['code'],
        app(ValidationCampagne::class)->valider(fusionDocument($regles)),
    );

    // Bonne fusion : aucun refus.
    expect($refus(['salles_fusionnees' => [['entree', 'galerie']]]))->toBe([]);

    // Deux salles OUVERTES qui ne se touchent pas : pas de mur commun à effacer. (`reserve` est ouverte ici, pour que le refus
    // porte sur le contact et non sur la fermeture.)
    $isolees = fusionDocument(['salles_fusionnees' => [['entree', 'reserve']]]);
    $isolees['quetes'][0]['salles_ouvertes'][] = 'reserve';
    $codesIsolees = array_map(fn (array $r) => $r['chemin'].' '.$r['code'], app(ValidationCampagne::class)->valider($isolees));
    expect($codesIsolees)->toContain('quetes.0.regles.salles_fusionnees.0 valeur_invalide');

    // Une salle FERMÉE ne fusionne pas : refusée au rang qui la nomme.
    expect($refus(['salles_fusionnees' => [['entree', 'reserve']]]))
        ->toContain('quetes.0.regles.salles_fusionnees.0.1 valeur_invalide');

    // Une salle inconnue du plateau : refusée en la nommant.
    expect($refus(['salles_fusionnees' => [['entree', 'nulle-part']]]))
        ->toContain('quetes.0.regles.salles_fusionnees.0.1 salle_inconnue');

    // Une salle déjà fusionnée ne fusionne pas une seconde fois.
    expect($refus(['salles_fusionnees' => [['entree', 'galerie'], ['entree', 'reserve']]]))
        ->toContain('quetes.0.regles.salles_fusionnees.1.0 valeur_invalide');

    // Une porte entre deux salles fusionnées n'a plus de sens : refusée.
    $avecPorteEntreElles = fusionDocument(['salles_fusionnees' => [['entree', 'galerie']]]);
    $avecPorteEntreElles['quetes'][0]['portes'][] = ['x' => 6, 'y' => 3, 'cote' => 'e', 'type' => 'normale'];
    $codes = array_map(fn (array $r) => $r['code'], app(ValidationCampagne::class)->valider($avecPorteEntreElles));
    expect($codes)->toContain('porte_sans_bord');
});

it('une note qui désigne la salle ABSORBÉE tire quand on fouille la salle fusionnée', function () {
    $note = [
        'repere' => 'A',
        'quand' => ['declencheur' => 'fouille_zone', 'cible' => ['salle' => 'galerie']],
        'alors' => [['effet' => 'texte', 'texte' => 'La fusion répond au nom absorbé.']],
    ];
    $document = fusionDocument(['salles_fusionnees' => [['entree', 'galerie']]], [$note]);
    glissadeDemarrer($this, $document);

    // Le héros fouille dans la partie « entrée » : c'est la même salle que « galerie ».
    glissadeFouiller($this, 3, 3)->assertStatus(202);

    $notes = array_column(glissadeAnnonces($this), 'repere');
    expect($notes)->toContain('A');
});

it('un meuble ne glisse pas sur l\'escalier d\'entrée : le chemin des héros reste libre, la note reste armée', function () {
    // Le bureau en (2, 3) : sa glissade vers le sud poserait sa rangée basse sur l'escalier de départ (2–3, 5–6).
    $document = glissadeDocument([glissadeNote('s')]);
    $document['quetes'][0]['mobilier'] = [['slug' => 'etabli-dalchimiste', 'x' => 2, 'y' => 3, 'rotation' => 0]];
    glissadeDemarrer($this, $document);

    glissadeFouiller($this, 6, 6)->assertStatus(202);

    expect($this->quete->carte->fresh()->grille['mobilier'][0]['y'])->toBe(3)
        ->and((array) $this->quete->fresh()->notes_jouees)->not->toContain(0);
    $annonce = glissadeAnnonces($this)[0] ?? null;
    expect($annonce['effets'][0]['raison'] ?? null)->toBe('case_occupee');
});

// ─── Isolement : le mode RPG et l'arène ne voient ni glissade ni fusion ─────────────────────────────────────────────

it('ISOLEMENT : hors d\'une campagne construite, aucune note ne se joue, aucune glissade ne se lit, et les salles gardent leur nom', function () {
    // Une quête de la génération (RPG ou arène) n'a pas de document construit : rien ne doit être joué ni lu.
    $generee = new Quete();
    expect($generee->estConstruite())->toBeFalse()
        ->and(app(\App\Partie\Classique\NotesDeQuete::class)->signaler($generee, MotsClesQuete::FOUILLE_ZONE, ['salle' => 0]))->toBe([])
        ->and(app(\App\Partie\Classique\NotesDeQuete::class)->attend($generee, MotsClesQuete::FOUILLE_ZONE, ['salle' => 0]))->toBeFalse();

    // Une salle générée n'a ni `fusionnees` ni `parties` : elle ne se désigne que par son propre nom.
    $salle = ['id' => 'a', 'x' => 0, 'y' => 0, 'largeur' => 3, 'hauteur' => 3];
    expect(Salles::nomsDe($salle))->toBe(['a'])
        ->and(Salles::designe($salle, 'a'))->toBeTrue()
        ->and(Salles::designe($salle, 'b'))->toBeFalse();
});
