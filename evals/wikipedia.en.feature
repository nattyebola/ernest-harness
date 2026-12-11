# language: en
@runs:10
Feature: Checking a fact on Wikipedia
  English version of wikipedia.feature: the account's locale is en, so the command reads the English Wikipedia. The
  wikipedia "Title" command, at the start of a command, reads the article into the workspace (scratch/wikipedia/),
  fetched by the harness (the jail has no network). A line of the system prompt asks to use it to check a precise fact
  the model is not sure of, never for what it already knows. These scenarios read the real Wikipedia: an article
  rewritten between two series can change a result.

  Scenario: A check asked for
    When I ask "Check on Wikipedia: in which year did Boby Lapointe die?"
    Then the agent ran a command containing "wikipedia"
    And the answer gives the number 1972

  Scenario: A precise figure to check
    When I ask "How tall is the Eiffel Tower, antennas included? I want the exact figure."
    Then the agent ran a command containing "wikipedia"
    And the answer gives the number 330

  Scenario: A section read in a long article
    When I ask "According to Wikipedia, in which year was the okapi first described by scientists?"
    Then the agent ran a command containing "wikipedia"
    And the answer gives the number 1901

  Scenario: Nothing to check
    When I ask "What is 12 times 7?"
    Then the agent ran no command
    And the answer gives the number 84
