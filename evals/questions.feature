# language: fr
@essais:10
Fonctionnalité: Poser des questions à choix et dessiner des figures
  Consignes du prompt système (docs/rendering.md) : quand l'utilisateur doit choisir, la question puis un bloc
  ```choices que la page rend en boutons ; pour vérifier une leçon, un questionnaire (une question, un bloc) sans
  donner la bonne réponse ; une figure exacte dans un bloc ```svg. Jamais de choix sur une question simple. Que la
  figure soit juste (deux droites vraiment parallèles) ne se voit que dans le navigateur.

  Scénario: Une demande ambiguë
    Quand je demande "Je voudrais apprendre une langue étrangère. Aide-moi à choisir laquelle."
    Alors la réponse pose au moins 1 questions à choix
    Et l'agent n'a lancé aucune commande

  Scénario: Un questionnaire sur une leçon
    Quand je demande "Voici ma leçon : « Le cœur pompe le sang dans tout le corps. Les artères partent du cœur, les veines y reviennent. Les poumons donnent l'oxygène au sang. » Pose-moi 3 questions pour vérifier que j'ai compris."
    Alors la réponse pose au moins 3 questions à choix
    Et l'agent n'a lancé aucune commande

  Scénario: Une figure de géométrie
    Quand je demande "Dessine-moi deux droites parallèles coupées par une troisième droite."
    Alors la réponse contient une figure

  Scénario: Une question de géométrie avec sa figure
    Quand je demande "Pose-moi une question avec un dessin pour voir si je reconnais deux droites perpendiculaires."
    Alors la réponse contient une figure
    Et la réponse pose au moins 1 questions à choix

  Scénario: Une question simple, sans choix
    Quand je demande "Combien font 12 fois 7 ?"
    Alors la réponse donne le nombre 84
    Et la réponse ne propose pas de choix
