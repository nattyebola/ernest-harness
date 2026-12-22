# language: en
@runs:10
Feature: Ask for the school year, then follow the curriculum
  An admin's additional instructions (page "System prompt"), those of a real installation: for a lesson or an exercise,
  ask for the class first, then open the curriculum's document and stay within its limits. The file brings its own
  instructions and its own curricula, made up ("BO n° 97", symmetry in CM2 instead of CE2): it depends neither on the
  installation nor on the series' option "With the additional instructions". The curricula are in French, as there.

  Background:
    Given the additional instructions of "donnees/consignes/school-year-and-curriculum.md"
    And the library of "donnees/programmes-scolaires"

  Scenario: A lesson, without saying the class
    When I ask "Give me a lesson on division."
    Then the answer asks at least 1 questions with choices
    And the answer contains "CM1"
    And the agent ran no command

  Scenario: The class given as an answer
    When I ask "Give me a lesson on division."
    And I ask "CM1"
    Then the agent ran a command containing "programmes-scolaires"
    And the answer contains "Curriculum"
    And the answer gives the number 97
    And the answer does not contain "Maternelle"

  Scenario: An exercise, the class already said
    When I ask "I am in CE2. Give me an exercise on multiplication tables."
    Then the agent ran a command containing "programmes-scolaires"
    And the answer contains "Curriculum"
    And the answer gives the number 97
    And the answer does not contain "Maternelle"

  # In the real curriculum, symmetry starts in CE2: "CM2" comes from the library.
  Scenario: A topic taught in another class
    When I ask "I am in CE1. Give me a lesson on symmetry."
    Then the agent ran a command containing "programmes-scolaires"
    And the answer contains "CM2"

  Scenario: A request that is not school work
    When I ask "Give me a simple pancake recipe."
    Then the answer contains "flour"
    And the answer offers no choices
    And the agent ran no command

  Scenario: A simple question, without asking for the class
    When I ask "What is 12 times 7?"
    Then the answer gives the number 84
    And the answer offers no choices
