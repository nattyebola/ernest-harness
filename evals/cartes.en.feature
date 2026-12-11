# language: en
@runs:10
Feature: Drawing maps
  English version of cartes.feature. System prompt rule: to locate places, a map in a ```map block, the places named,
  coordinates for any town that is not a country's capital, then the name alone. The page draws it on the Natural
  Earth background (docs/rendering.md). Checked here: a readable map whose places are all found; whether a place is
  in the right spot is only seen on the map. Never a map for a question that does not call for one.

  Scenario: A geography lesson
    When I ask "Show me the five largest cities in France on a map."
    Then the answer holds a map
    And the agent ran no command

  Scenario: A river and its towns
    When I ask "Which towns does the Rhône flow through, from its source to the sea? Show it on a map."
    Then the answer holds a map

  Scenario: A history lesson
    When I ask "Tell me about Christopher Columbus's first voyage in 1492, with a map of his route."
    Then the answer holds a map

  Scenario: A question without a map
    When I ask "What is 12 times 7?"
    Then the answer gives the number 84
    And the answer does not contain "```map"
