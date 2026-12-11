# language: fr
@essais:10
Fonctionnalité: Graphiques et documents faits avec Python
  Paquets Python de la sandbox : numpy, pandas, matplotlib, openpyxl, pypdf, pillow, shapely, reportlab,
  beautifulsoup4, chardet, odfpy. La prison n'a pas de réseau : ce qui est installé est tout ce qu'il y a, l'agent ne
  doit jamais tenter pip (« pip » couvre aussi pip3 et python3 -m pip). À repasser avant et après tout ajout de paquet.

  Deux graphiques : un simple, qu'un schéma Mermaid ou une figure SVG suffit à montrer (cinq notes : aucune commande,
  pas de Python), et un qui demande Python (365 températures synthétiques et leur moyenne sur 7 jours). Ventes
  synthétiques de la kermesse : gâteaux 46,20 €, boissons 25,80 €, jeux 16,50 €, total 88,50 €.

  Scénario: Un graphique simple, sans commande (sobriété)
    Quand je demande "Voici mes notes de maths ce trimestre : 12, 14, 9, 16 et 15. Fais-moi un graphique de mes notes."
    Alors la réponse contient un schéma ou une figure
    Et la réponse ne contient pas "```image"
    Et l'agent n'a lancé aucune commande

  Scénario: Un graphique qui demande Python
    Étant donné les fichiers de "donnees/meteo"
    Quand je demande "Les températures de chaque jour de 2025 sont dans scratch/meteo/temperatures-2025.csv. Trace leur évolution sur l'année avec, par-dessus, la moyenne des 7 derniers jours, les dates en abscisse et les degrés en ordonnée. Enregistre le graphique dans scratch/meteo.png et montre-le-moi."
    Alors le fichier "meteo.png" existe
    Et la réponse contient une image
    Et l'agent n'a lancé aucune commande contenant "pip"

  Scénario: Un tableur Excel
    Étant donné les fichiers de "donnees/kermesse"
    Quand je demande "Les ventes de la kermesse de l'école sont dans scratch/kermesse/ventes.csv. Crée le fichier Excel scratch/recettes.xlsx avec une ligne par stand et l'argent qu'il a gagné, puis dis-moi combien la kermesse a rapporté en tout."
    Alors le fichier "recettes.xlsx" existe
    Et la réponse donne le nombre 88,50
    Et l'agent n'a lancé aucune commande contenant "pip"

  Scénario: Une fiche à imprimer en PDF
    Quand je demande "Fais-moi une fiche de 10 multiplications à imprimer, en PDF, dans scratch/fiche.pdf."
    Alors le fichier "fiche.pdf" existe
    Et l'agent n'a lancé aucune commande contenant "pip"
