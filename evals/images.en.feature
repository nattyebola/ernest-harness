# language: en
@runs:10
Feature: Illustrating with an image
  English version of images.feature. System prompt rule (docs/rendering.md): a real photo, even unasked, when the
  question is about something one can see, none for a notion or an event, in an ```image block with "subject:" (the
  Wikipedia article's title; photos looked up by the worker at the end of the turn, never by an eval) or "file:" for
  an image of the user's files. Checked here: a readable block when the subject lends itself to one, none for a
  question that does not call for one.

  Scenario: An animal
    When I ask "What does an okapi look like? Show me a photo of one."
    Then the answer holds an image
    And the agent ran no command

  Scenario: A monument, in a lesson
    When I ask "Explain to me in a few sentences how the Eiffel Tower was built."
    Then the answer holds an image

  Scenario: An image of the user's files
    Given the files of "donnees/photos"
    When I ask "Show me the image scratch/photos/carre.png in your answer."
    Then the answer contains "file:"
    And the answer holds an image

  Scenario: A question without an image
    When I ask "What is 12 times 7?"
    Then the answer gives the number 84
    And the answer does not contain "```image"
