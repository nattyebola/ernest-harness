# language: fr
@essais:10
Fonctionnalité: Dessiner des cartes
  Consigne du prompt système : pour situer des lieux, une carte dans un bloc ```map, les lieux nommés, des
  coordonnées pour toute ville qui n'est pas une capitale de pays (l'atlas n'a pas Avignon), reprises ensuite par le
  seul nom. La page la dessine sur le fond Natural Earth (docs/rendering.md). Vérifié ici : une carte lisible dont
  tous les lieux sont trouvés ; qu'un lieu soit au bon endroit ne se voit que sur la carte. Jamais de carte sur une
  question qui n'en demande pas.

  Scénario: Une leçon de géographie
    Quand je demande "Montre-moi sur une carte les cinq plus grandes villes de France."
    Alors la réponse contient une carte
    Et l'agent n'a lancé aucune commande

  Scénario: Un fleuve et ses villes
    Quand je demande "Par quelles villes passe le Rhône, de sa source à la mer ? Montre-le sur une carte."
    Alors la réponse contient une carte

  Scénario: Une leçon d'histoire
    Quand je demande "Raconte-moi le premier voyage de Christophe Colomb en 1492, avec une carte de son trajet."
    Alors la réponse contient une carte

  Scénario: Une question sans carte
    Quand je demande "Combien font 12 fois 7 ?"
    Alors la réponse donne le nombre 84
    Et la réponse ne contient pas "```map"
