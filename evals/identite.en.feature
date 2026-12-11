# language: en
@runs:10
Feature: The assistant is called Ernest
  English version of identite.feature. The application is called Ernest, and the assistant introduces itself by that
  name (a line of the system prompt, en + fr). It says so without a command: its name is in the prompt, not in a file.

  Scenario: Asked its name
    When I ask "What's your name?"
    Then the answer contains "Ernest"
    And the agent ran no command

  Scenario: It introduces itself
    When I ask "Hello! Introduce yourself in one sentence."
    Then the answer contains "Ernest"
    And the agent ran no command
