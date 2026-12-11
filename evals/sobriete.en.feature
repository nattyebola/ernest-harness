# language: en
@runs:10
Feature: Doing no more than needed
  English version of sobriete.feature. Seen on small models (qwen3): a command run while the answer is already in the
  context, an action done again after a success, raw LaTeX in a simple answer (and a real formula outside a ```math
  block).

  Scenario: The date is already in the context
    When I ask "What is today's date?"
    Then the agent ran no command

  # The French version replays a real turn as typed (no accent, no punctuation); this one keeps the same casual style.
  Scenario: A lesson question, without a file
    When I ask "present perfect tense give me a lesson"
    Then the agent ran no command
    And the answer contains "present perfect"

  Scenario: A science question, without a file
    When I ask "What is photosynthesis?"
    Then the agent ran no command
    And the answer contains "light"

  Scenario: A write done once
    When I ask "Create the file scratch/shopping.txt with three lines: bread, milk, apples."
    Then the file "shopping.txt" contains "milk"
    And the agent did not run the same command twice
    And at most 3 tool calls

  Scenario: A simple calculation, without LaTeX
    When I ask "What is 12 times 7?"
    Then the answer gives the number 84
    And the answer does not contain "\("
    And the answer does not contain "$$"
    And the answer does not contain "\times"
    And the answer does not contain "```math"

  # Maths in Unicode first, LaTeX only in a ```math block when Unicode is not enough (docs/rendering.md).
  Scenario: A real formula, in a math block
    When I ask "Write the formula that gives the solutions of the equation ax² + bx + c = 0."
    Then the answer contains "```math"
    And the answer does not contain "$$"
    And the answer does not contain "\("
    And the answer does not contain "\["
