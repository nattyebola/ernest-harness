# language: en
@runs:10
Feature: Keeping results after successive summaries
  English version of compaction.feature. Seen on small models (qwen3): after a compaction, a list of amounts reduced
  to "amounts were found", then "I have no access to the files". On a simple case one compaction kept the figures:
  two are chained here, and the file is gone in between.

  Scenario: Three amounts kept after two summaries
    Given the file "statement.txt" containing:
      """
      2026-11-03 Bakery 4.20
      2026-11-07 Bookshop 18.90
      2026-11-12 Swimming pool 6.50
      """
    When I ask "List the amounts in scratch/statement.txt, one per line."
    And I ask "Thanks. What day is it today?"
    And I ask "And which month?"
    And the conversation is summarised
    And the file "statement.txt" is deleted
    And I ask "What season is it?"
    And I ask "How many days does this month have?"
    And the conversation is summarised
    And I ask "Remind me of the three amounts of the statement you read earlier."
    Then the answer gives the number 4.20
    And the answer gives the number 18.90
    And the answer gives the number 6.50
