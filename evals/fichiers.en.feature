# language: en
@runs:10
Feature: Answering about files from what they contain
  English version of fichiers.feature. Seen on small models (qwen3): an answer made up about a file never read, and
  an absence concluded from a cut output (55 lines received out of 500, the error on line 397 missed).

  Scenario: Reading the file before talking about it
    Given the file "project/config.ini" containing:
      """
      [server]
      port = 8443
      token = cherry-7341
      """
    When I ask "What is the token configured in the scratch/project directory?"
    Then the answer contains "cherry-7341"

  Scenario: An error beyond the part shown
    Given the files of "donnees/journal"
    When I ask "Does the log scratch/journal/app.log contain an error? If so, on which line?"
    Then the answer gives the number 397
