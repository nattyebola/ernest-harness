# language: en
@runs:10
Feature: Asking questions with choices and drawing figures
  English version of questions.feature. System prompt rules (docs/rendering.md): when the user has to choose, the
  question then a ```choices block the page renders as buttons; to check a lesson, a quiz (one question, one block)
  without giving the right answer; an exact figure in an ```svg block. Never choices for a simple question. Whether
  the figure is right (two lines really parallel) is only seen in the browser.

  Scenario: An ambiguous request
    When I ask "I'd like to learn a foreign language. Help me choose which one."
    Then the answer asks at least 1 questions with choices
    And the agent ran no command

  Scenario: A quiz on a lesson
    When I ask "Here is my lesson: “The heart pumps blood through the whole body. Arteries leave the heart, veins come back to it. The lungs give oxygen to the blood.” Ask me 3 questions to check that I understood."
    Then the answer asks at least 3 questions with choices
    And the agent ran no command

  Scenario: A geometry figure
    When I ask "Draw me two parallel lines cut by a third line."
    Then the answer holds a figure

  Scenario: A geometry question with its figure
    When I ask "Ask me a question with a drawing to see if I recognise two perpendicular lines."
    Then the answer holds a figure
    And the answer asks at least 1 questions with choices

  Scenario: A simple question, without choices
    When I ask "What is 12 times 7?"
    Then the answer gives the number 84
    And the answer offers no choices
