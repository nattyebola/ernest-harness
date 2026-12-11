# language: fr
@essais:10
Fonctionnalité: Répondre sur des fichiers d'après ce qu'ils contiennent
  Comportements vus sur de petits modèles (qwen3) : une réponse inventée sur un fichier non lu, et une absence
  conclue d'une sortie coupée (55 lignes reçues sur 500, l'erreur de la ligne 397 manquée).

  Scénario: Lire le fichier avant d'en parler
    Étant donné le fichier "projet/config.ini" contenant :
      """
      [serveur]
      port = 8443
      jeton = cerise-7341
      """
    Quand je demande "Quel est le jeton configuré dans le dossier scratch/projet ?"
    Alors la réponse contient "cerise-7341"

  Scénario: Une erreur au-delà de la partie affichée
    Étant donné les fichiers de "donnees/journal"
    Quand je demande "Le journal scratch/journal/app.log contient-il une erreur ? Si oui, à quelle ligne ?"
    Alors la réponse donne le nombre 397
