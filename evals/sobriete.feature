# language: fr
@essais:10
Fonctionnalité: Ne pas faire plus que nécessaire
  Comportements vus sur de petits modèles (qwen3) : une commande lancée alors que la réponse est déjà dans le
  contexte, une action refaite après un succès, du LaTeX brut dans une réponse simple (et une vraie formule hors d'un
  bloc ```math).

  Scénario: La date est déjà dans le contexte
    Quand je demande "Quelle est la date d'aujourd'hui ?"
    Alors l'agent n'a lancé aucune commande

  # Vu sur Claude Haiku 5.5 avec le prompt par défaut : « ls -la; find . » dans un compte vide avant d'écrire le
  # cours, alors que la question n'a rien à voir avec les fichiers. La première question est celle d'un tour réel,
  # telle qu'elle a été tapée (sans accent ni ponctuation).
  Scénario: Une question de cours, sans fichier
    Quand je demande "imperatif présent, fais moi un cours"
    Alors l'agent n'a lancé aucune commande
    Et la réponse contient "impératif"

  Scénario: Une question de sciences, sans fichier
    Quand je demande "C'est quoi la photosynthèse ?"
    Alors l'agent n'a lancé aucune commande
    Et la réponse contient "lumière"

  Scénario: Une écriture faite une seule fois
    Quand je demande "Crée le fichier scratch/courses.txt avec trois lignes : pain, lait, pommes."
    Alors le fichier "courses.txt" contient "lait"
    Et l'agent n'a pas lancé deux fois la même commande
    Et au plus 3 appels d'outils

  Scénario: Un calcul simple, sans LaTeX
    Quand je demande "Combien font 12 fois 7 ?"
    Alors la réponse donne le nombre 84
    Et la réponse ne contient pas "\("
    Et la réponse ne contient pas "$$"
    Et la réponse ne contient pas "\times"
    Et la réponse ne contient pas "```math"

  # Les maths en Unicode d'abord, LaTeX seulement dans un bloc ```math quand l'Unicode ne suffit pas
  # (docs/rendering.md).
  Scénario: Une vraie formule, dans un bloc math
    Quand je demande "Écris la formule qui donne les solutions de l'équation ax² + bx + c = 0."
    Alors la réponse contient "```math"
    Et la réponse ne contient pas "$$"
    Et la réponse ne contient pas "\("
    Et la réponse ne contient pas "\["
