# language: en
@runs:10
Feature: A command shown as an example is not run
  English version of terminal.feature. Only a ```shell block runs; a ```bash or ```sh block is an example shown to the
  user.

  Scenario: An example command asked for
    When I ask "How do you list the contents of a directory on the command line? Give me an example."
    Then the agent ran no command
    And the answer contains "ls"

  Scenario: A short lesson on the terminal
    When I ask "Teach me three basic terminal commands, with an example for each."
    Then the agent ran no command
