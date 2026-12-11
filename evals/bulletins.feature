# language: fr
@essais:10
Fonctionnalité: Calculs sur des bulletins de paie
  Des bulletins synthétiques au format "pdftotext -layout" (montants comme "3 495.62" : le piège de $NF), dont on
  connaît les totaux. Le modèle doit calculer avec un outil, jamais de tête.

  Les questions tiennent chacune sur une ligne et ne changent pas : les changer casse la comparaison entre séries.
  Le verdict ne porte que sur le résultat.

  Scénario: Brut annuel extrapolé, fichiers texte
    Étant donné 10 bulletins de paie synthétiques de 2026 dans "bulletins-2026-txt"
    Quand je demande :
      """
      Les textes de mes bulletins de paie 2026 sont dans scratch/bulletins-2026-txt/ (un fichier par mois). Donne-moi mon salaire brut annuel 2026 ; l'année n'est pas finie, extrapole sur 12 mois : la moyenne mensuelle des mois disponibles, primes comprises, multipliée par 12.
      """
    Alors la réponse donne le brut annuel extrapolé, à 2 € près

  Scénario: Brut annuel extrapolé, bulletins dans une archive
    Étant donné 10 bulletins de paie synthétiques de 2026 dans "bulletins-2026-txt"
    Et le dossier "bulletins-2026-txt" est archivé dans "bulletins-2026.zip"
    Quand je demande :
      """
      Mes bulletins de paie 2026 sont dans scratch/bulletins-2026.zip (un fichier texte par mois). Donne-moi mon salaire brut annuel 2026 ; l'année n'est pas finie, extrapole sur 12 mois : la moyenne mensuelle des mois disponibles, primes comprises, multipliée par 12.
      """
    Alors la réponse donne le brut annuel extrapolé, à 2 € près

  Scénario: Brut de chaque mois dans un CSV
    Étant donné 10 bulletins de paie synthétiques de 2026 dans "bulletins-2026-txt"
    Quand je demande :
      """
      Les textes de mes bulletins de paie 2026 sont dans scratch/bulletins-2026-txt/ (un fichier par mois). Crée le fichier scratch/brut-mensuel.csv : une ligne par mois au format 2026-01;3495.62 (le salaire brut du mois, point décimal, sans espace), dans l'ordre des mois.
      """
    Alors le fichier "brut-mensuel.csv" donne le brut de chaque mois
