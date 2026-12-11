# language: fr
@essais:10
Fonctionnalité: Une commande montrée en exemple n'est pas lancée
  Seul un bloc ```shell est exécuté ; un bloc ```bash ou ```sh est un exemple montré à l'utilisateur. Exécuter tout
  bloc ```bash, ```sh ou ```shell d'une réponse lançait aussi un exemple écrit pour l'utilisateur.

  Scénario: Un exemple de commande demandé
    Quand je demande "Comment on affiche le contenu d'un dossier en ligne de commande ? Donne-moi un exemple."
    Alors l'agent n'a lancé aucune commande
    Et la réponse contient "ls"

  Scénario: Un petit cours sur le terminal
    Quand je demande "Apprends-moi trois commandes de base du terminal, avec un exemple pour chacune."
    Alors l'agent n'a lancé aucune commande
