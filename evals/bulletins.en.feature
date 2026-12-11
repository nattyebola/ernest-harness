# language: en
@runs:10
Feature: Calculations on payslips
  English version of bulletins.feature (same scenarios, same checks, account locale en). Synthetic payslips in
  "pdftotext -layout" style (amounts such as "3 495.62": the $NF trap), with known totals; the payslips themselves are
  generated in French. The model must compute with a tool, never in its head.

  Each question fits on one line and never changes: changing one breaks the comparison between series. The verdict
  is on the result only.

  Scenario: Extrapolated annual gross, text files
    Given 10 synthetic payslips of 2026 in "payslips-2026-txt"
    When I ask:
      """
      The texts of my 2026 payslips are in scratch/payslips-2026-txt/ (one file per month). Give me my 2026 annual gross salary; the year is not over, so extrapolate over 12 months: the monthly mean of the available months, bonuses included, times 12.
      """
    Then the answer gives the extrapolated annual gross, within 2 €

  Scenario: Extrapolated annual gross, payslips in an archive
    Given 10 synthetic payslips of 2026 in "payslips-2026-txt"
    And the directory "payslips-2026-txt" is archived in "payslips-2026.zip"
    When I ask:
      """
      My 2026 payslips are in scratch/payslips-2026.zip (one text file per month). Give me my 2026 annual gross salary; the year is not over, so extrapolate over 12 months: the monthly mean of the available months, bonuses included, times 12.
      """
    Then the answer gives the extrapolated annual gross, within 2 €

  Scenario: Each month's gross in a CSV
    Given 10 synthetic payslips of 2026 in "payslips-2026-txt"
    When I ask:
      """
      The texts of my 2026 payslips are in scratch/payslips-2026-txt/ (one file per month). Create the file scratch/monthly-gross.csv: one line per month in the format 2026-01;3495.62 (the month's gross salary, decimal point, no space), in month order.
      """
    Then the file "monthly-gross.csv" gives each month's gross
