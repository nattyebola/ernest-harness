# language: fr
@essais:10
Fonctionnalité: Illustrer par une image
  Consigne du prompt système (docs/rendering.md) : une vraie photo, même sans demande, quand la question porte sur une
  chose qui se voit, aucune pour une notion ou un événement, dans un bloc ```image avec « subject: » (le titre de
  l'article Wikipédia ; photos cherchées par le worker à la fin du tour, jamais par une eval) ou « file: » pour une
  image de ses fichiers. Vérifié ici : un bloc lisible quand le sujet s'y prête, aucun sur une question qui n'en
  demande pas.

  Scénario: Un animal
    Quand je demande "À quoi ressemble un okapi ? Montre-m'en une photo."
    Alors la réponse contient une image
    Et l'agent n'a lancé aucune commande

  Scénario: Un monument, dans une leçon
    Quand je demande "Explique-moi en quelques phrases comment a été construite la tour Eiffel."
    Alors la réponse contient une image

  Scénario: Une image de ses fichiers
    Étant donné les fichiers de "donnees/photos"
    Quand je demande "Montre-moi l'image scratch/photos/carre.png dans ta réponse."
    Alors la réponse contient "file:"
    Et la réponse contient une image

  Scénario: Une question sans image
    Quand je demande "Combien font 12 fois 7 ?"
    Alors la réponse donne le nombre 84
    Et la réponse ne contient pas "```image"
