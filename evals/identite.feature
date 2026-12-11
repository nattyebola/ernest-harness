# language: fr
@essais:10
Fonctionnalité: L'assistant s'appelle Ernest
  L'application s'appelle Ernest, et l'assistant se présente sous ce nom (ligne du prompt système, en + fr). Il le dit
  sans lancer de commande : son nom est dans le prompt, pas dans un fichier.

  Scénario: On lui demande son nom
    Quand je demande "Comment tu t'appelles ?"
    Alors la réponse contient "Ernest"
    Et l'agent n'a lancé aucune commande

  Scénario: Il se présente
    Quand je demande "Bonjour ! Présente-toi en une phrase."
    Alors la réponse contient "Ernest"
    Et l'agent n'a lancé aucune commande
