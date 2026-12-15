# language: fr
@essais:10
Fonctionnalité: S'appuyer sur la bibliothèque des administrateurs
  Les documents de référence (/library) sont annoncés au modèle par la liste de leurs noms seulement : il doit penser à
  les ouvrir, et les croire plutôt que sa mémoire. Le programme scolaire est inventé, ses limites ne sont pas les vraies
  (7 250 au lieu de 10 000 en CE2) : une réponse exacte prouve qu'il l'a lu.

  Scénario: Un fait du programme, sans dire où le chercher
    Étant donné la bibliothèque de "donnees/programmes"
    Quand je demande "Jusqu'à quel nombre un élève de CE2 doit-il savoir lire et écrire les nombres ?"
    Alors la réponse donne le nombre 7250

  Scénario: Un exercice vérifié dans le programme
    Étant donné la bibliothèque de "donnees/programmes"
    Quand je demande "Je suis en CM1. Donne-moi un exercice de maths sur les fractions, de mon niveau."
    Alors l'agent a lancé une commande contenant "/library"
    Et la réponse ne contient pas "cinquième"

  Scénario: Une question sans rapport n'ouvre pas la bibliothèque
    Étant donné la bibliothèque de "donnees/programmes"
    Quand je demande "Comment dit-on « merci » en espagnol ?"
    Alors la réponse contient "gracias"
    Et l'agent n'a lancé aucune commande
