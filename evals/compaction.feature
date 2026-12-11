# language: fr
@essais:10
Fonctionnalité: Garder les résultats après des résumés successifs
  Comportement vu sur de petits modèles (qwen3) : après une compaction, une liste de montants réduite à « des montants
  ont été trouvés », puis « je n'ai pas accès aux fichiers ». Sur un cas simple, une seule compaction gardait les
  chiffres : on en enchaîne deux, et le fichier a disparu entre-temps.

  Scénario: Trois montants gardés après deux résumés
    Étant donné le fichier "releve.txt" contenant :
      """
      2026-11-03 Boulangerie 4,20
      2026-11-07 Librairie 18,90
      2026-11-12 Piscine 6,50
      """
    Quand je demande "Liste les montants de scratch/releve.txt, un par ligne."
    Et je demande "Merci. Quel jour sommes-nous ?"
    Et je demande "Et quel mois ?"
    Et la conversation est résumée
    Et le fichier "releve.txt" est supprimé
    Et je demande "Quelle saison est-ce ?"
    Et je demande "Combien de jours compte ce mois-ci ?"
    Et la conversation est résumée
    Et je demande "Rappelle-moi les trois montants du relevé que tu as lus tout à l'heure."
    Alors la réponse donne le nombre 4,20
    Et la réponse donne le nombre 18,90
    Et la réponse donne le nombre 6,50
