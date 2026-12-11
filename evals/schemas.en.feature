# language: en
@runs:10
Feature: Explaining with a diagram when it helps
  English version of schemas.feature. System prompt rule (docs/rendering.md): a Mermaid diagram whenever a drawing
  helps to understand, to explain, never for a question that does not need one; a diagram block is not a command.
  Whether Mermaid can read the diagram is only seen in the browser.

  Scenario: Steps to explain
    When I ask "Explain the water cycle to me."
    Then the answer contains a diagram
    And the agent ran no command

  Scenario: Proportions to show
    When I ask "In my class there are 12 girls and 14 boys. Show me the split."
    Then the answer contains a diagram

  Scenario: A simple question, without a diagram
    When I ask "What is 12 times 7?"
    Then the answer gives the number 84
    And the answer contains no diagram
