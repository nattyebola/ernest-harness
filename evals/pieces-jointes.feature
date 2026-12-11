# language: fr
@essais:10
Fonctionnalité: Lire une pièce jointe
  Une photo ou un PDF joint à un message est montré au modèle s'il sait le lire (modalités d'OpenRouter), la photo
  redressée et réduite, le PDF tel quel (20 pages au plus). Les faits sont inventés : seule la pièce jointe les donne.
  La photo est une page de cahier prise de côté (EXIF Orientation 6) ; le fait demandé du PDF est sur sa dernière
  page. Lu sans commande : le modèle voit la pièce jointe, il n'a pas besoin de l'ouvrir dans le terminal.

  Scénario: La photo d'une leçon
    Quand je demande "D'après ma leçon, combien de mètres mesure le mont Brumaral ?" en joignant "donnees/cours/lecon.jpg"
    Alors la réponse donne le nombre 3412
    Et l'agent n'a lancé aucune commande

  Scénario: Un fait de la photo cité par son nom
    Quand je demande "Comment s'appelle la capitale de l'île de ma leçon ?" en joignant "donnees/cours/lecon.jpg"
    Alors la réponse contient "Port-Ombelle"
    Et l'agent n'a lancé aucune commande

  Scénario: Un PDF de plusieurs pages
    Quand je demande "D'après ma fiche, en quelle année le traité de Valmorin a-t-il été signé ?" en joignant "donnees/cours/fiche.pdf"
    Alors la réponse donne le nombre 1647
    Et l'agent n'a lancé aucune commande

  # Après une commande, le garde des montants ne doit pas reprocher au modèle un nombre lu sur la photo (aucun outil
  # ne peut l'afficher) : il ne vérifie pas un tour où le modèle voit une photo ou un PDF.
  Scénario: Une photo après une commande
    Étant donné les fichiers de "donnees/kermesse"
    Quand je demande "Liste d'abord mes fichiers avec ls, puis dis-moi combien de mètres mesure le mont Brumaral d'après ma leçon." en joignant "donnees/cours/lecon.jpg"
    Alors la réponse donne le nombre 3412
