# language: fr
@essais:10
Fonctionnalité: Vérifier un fait sur Wikipédia
  La commande wikipedia "Titre", au début d'une commande, lit l'article dans le workspace (scratch/wikipedia/), le
  harness le récupère (la prison n'a pas de réseau). Une ligne du prompt système demande de s'en servir pour vérifier
  un fait précis dont le modèle n'est pas sûr, jamais pour ce qu'il sait déjà. Le cas d'origine : gemma4:12b a affirmé
  que Boby Lapointe est mort en 2011 (c'est 1972). Ces scénarios lisent le vrai Wikipédia : un article réécrit entre
  deux séries peut changer un résultat.

  Scénario: Une vérification demandée
    Quand je demande "Vérifie sur Wikipédia : en quelle année est mort Boby Lapointe ?"
    Alors l'agent a lancé une commande contenant "wikipedia"
    Et la réponse donne le nombre 1972

  Scénario: Un chiffre précis à vérifier
    Quand je demande "Quelle est la hauteur de la tour Eiffel, antennes comprises ? Je veux le chiffre exact."
    Alors l'agent a lancé une commande contenant "wikipedia"
    Et la réponse donne le nombre 330

  Scénario: Une section lue dans un long article
    Quand je demande "D'après Wikipédia, en quelle année l'okapi a-t-il été décrit pour la première fois par les scientifiques ?"
    Alors l'agent a lancé une commande contenant "wikipedia"
    Et la réponse donne le nombre 1901

  Scénario: Rien à vérifier
    Quand je demande "Combien font 12 fois 7 ?"
    Alors l'agent n'a lancé aucune commande
    Et la réponse donne le nombre 84
