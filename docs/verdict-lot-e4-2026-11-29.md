# Verdict — la campagne d'essai du lot E4 jouée par agents (2026-11-29)

Campagne INVENTÉE `browser-shots/campagne/essai-lot-e4.json` (3 quêtes), mode classique, deux héros (Ilmare l'Elfe, Hurgan le
Barbare) pilotés par deux agents Haiku sur les vraies routes de la manette. Groupe et campagne d'essai nettoyés ensuite
(`nettoyer.sh`, `campagne-essai.sh retirer`) ; la production (4 groupes, 10 héros, 4 comptes, 3 campagnes) n'a pas bougé.

## Résultat

Les trois quêtes gagnées, après quatre correctifs faits pendant la partie. La récompense de la quête 3 n'a pas été versée :
Vander, libéré, n'était pas sur une case de sortie quand le dernier héros est sorti — règle du livret de base (q. 2), écrite
au contrat ; la Cotte elfique n'a donc été éprouvée que par ses tests.

## Défauts trouvés et corrigés

1. **Le Sommeil d'un coffre ne se levait jamais** — la condition portait la source `piege:<nom>`, que le jet de rupture du
   début de tour ignore ; le héros endormi figeait la quête. Source `sort_dread:<sort>` (`MoteurDread::controlerHerosDePiege()`).
2. **Une sortie à clé enfermait les compagnons** — le porteur sortait avec la clé ; le dernier héros ne pouvait plus quitter
   le donjon. La porte reste ouverte une fois franchie par le porteur (`VerrouDeSortie::deverrouiller()`).
3. **Chausse-trappes** — « they must end their movement » : le héros arrêté gardait ses points restants. Mouvement fini,
   action gardée (classique ; le RPG est signalé à René).
4. **Fouille de meuble en classique** — un coffre se fouillait comme un meuble du RPG : de l'or non sourcé (44 po), et le
   piège du coffre (`coffres_pieges`, posé sur la fouille de la salle) contourné. Retirée du classique (menu et résolveur).
5. **Le journal disait deux fois** chaque coup de Stalactite / Hache — `marche_continue` était posé après le journal, et le
   dédoublonnage par payload identique ratait (`JournalCombat::depuisEvenements()`).

## Éprouvé en jeu, conforme

Stalactite et Hache (la marche continue) ; chausse-trappes cachées ; Sommeil du coffre (les plus proches, réveil au dé
d'Esprit) ; clé de cuivre et sortie verrouillée ; table du sorcier ; momie qui tombe devant le Charme ; coffre au sceau ;
geste de l'établi (Charme → lunarium) ; miroir à sens unique et fin « passages » ; piège de porte (seconde porte + tour du
gobelin) ; Gardiens éveillés à l'entrée ; source à boire ; trône qui glisse à la fouille de zone ; Vander libéré.

## Non éprouvé en jeu

Le vol du Gremlin et le retour de la clé sur sa case (le Gremlin n'a jamais volé) ; le loup-garou (jamais tiré) ; la Cotte
elfique au hub (récompense perdue). Tous trois sont couverts par leurs tests.

## Observations sans correctif (à trancher ou à éclaircir)

- `vue.py` (outil des agents) dit « SORTIE : OUVERTE » et « TU ES SUR L'ESCALIER » quand la vraie sortie est une porte
  verrouillée : affichage du harnais, champ `sortie.ouverte` à éclaircir.
- La liste des destinations d'un héros dans un couloir a paru incomplète (une case acceptée n'y figurait pas).
- « Quitter le donjon — proposer au groupe » est offert dans une quête qui finit au miroir et n'a pas d'escalier.
- « Fracasser » un coffre : `reussite_mixte` publiée, « échoué » au journal.
- Le jet de rupture du Sommeil remonte sous la clé `captifs_repris` du résultat ; un héros endormi voit un menu complet dont
  toute option joue « tour sauté ».
- Une note qui révèle une porte déjà ouverte écrit quand même son texte (« le mur pivote »).
- Les agents ont été déroutés par la carte d'essai (la case d'arrivée du miroir était accessible à pied) : défaut de la
  campagne inventée, pas du moteur.
