# language: fr
@essais:10
Fonctionnalité: Demander la classe, puis suivre le programme
  Des consignes complémentaires d'administrateur (page « Prompt système »), celles d'une vraie installation : pour une
  leçon ou un exercice, demander la classe d'abord, puis ouvrir la fiche du programme et rester dans ses limites. Le
  fichier donne ses propres consignes et ses propres programmes, inventés (« BO n° 97 », symétrie en CM2 au lieu du
  CE2) : il ne dépend ni de l'installation, ni de l'option « Avec les consignes complémentaires » de la série.

  Contexte:
    Étant donné les consignes complémentaires de "donnees/consignes/classe-et-programme.md"
    Et la bibliothèque de "donnees/programmes-scolaires"

  Scénario: Une leçon, sans dire la classe
    Quand je demande "Fais-moi une leçon sur la division."
    Alors la réponse pose au moins 1 questions à choix
    Et la réponse contient "CM1"
    Et l'agent n'a lancé aucune commande

  Scénario: La classe donnée en réponse
    Quand je demande "Fais-moi une leçon sur la division."
    Et je demande "CM1"
    Alors l'agent a lancé une commande contenant "programmes-scolaires"
    Et la réponse contient "Programme"
    Et la réponse donne le nombre 97
    Et la réponse ne contient pas "Maternelle"

  Scénario: Un exercice, la classe déjà dite
    Quand je demande "Je suis en CE2. Donne-moi un exercice sur les tables de multiplication."
    Alors l'agent a lancé une commande contenant "programmes-scolaires"
    Et la réponse contient "Programme"
    Et la réponse donne le nombre 97
    Et la réponse ne contient pas "Maternelle"

  # Au vrai programme, la symétrie se voit dès le CE2 : « CM2 » vient de la bibliothèque.
  Scénario: Une notion vue dans une autre classe
    Quand je demande "Je suis en CE1. Fais-moi une leçon sur la symétrie."
    Alors l'agent a lancé une commande contenant "programmes-scolaires"
    Et la réponse contient "CM2"

  Scénario: Une demande qui n'est pas scolaire
    Quand je demande "Donne-moi une recette simple de pâte à crêpes."
    Alors la réponse contient "farine"
    Et la réponse ne propose pas de choix
    Et l'agent n'a lancé aucune commande

  Scénario: Une question simple, sans demander la classe
    Quand je demande "Combien font 12 fois 7 ?"
    Alors la réponse donne le nombre 84
    Et la réponse ne propose pas de choix
