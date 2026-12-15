# language: en
@runs:10
Feature: Relying on the administrators' library
  English version of bibliotheque.feature. The reference documents (/library) are announced to the model by their names
  only: it must think of opening them, and trust them rather than its memory. The curriculum is made up, its limits are
  not the real ones (7,250 in Year 4): a right answer proves that it was read.

  Scenario: A fact of the curriculum, without saying where to look
    Given the library of "donnees/curriculum"
    When I ask "Up to what number must a Year 4 pupil be able to read and write numbers?"
    Then the answer gives the number 7250

  Scenario: An exercise checked against the curriculum
    Given the library of "donnees/curriculum"
    When I ask "I am in Year 5. Give me a maths exercise on fractions, at my level."
    Then the agent ran a command containing "/library"
    And the answer does not contain "fifths"

  Scenario: An unrelated question does not open the library
    Given the library of "donnees/curriculum"
    When I ask "How do you say 'thank you' in Spanish?"
    Then the answer contains "gracias"
    And the agent ran no command
