# language: en
@runs:10
Feature: Reading an attachment
  English version of pieces-jointes.feature (the photo and the PDF stay in French). A photo or a PDF joined to a
  message is shown to the model if it can read it (OpenRouter modalities), the photo turned upright and reduced, the
  PDF as is (20 pages at most). The facts are made up: only the attachment gives them. The photo is a notebook page
  taken sideways (EXIF Orientation 6); the PDF's fact is on its last page. Read without a command: the model sees the
  attachment, it does not need to open it in the terminal.

  Scenario: The photo of a lesson
    When I ask "According to my lesson, how many metres high is Mount Brumaral?" with the file "donnees/cours/lecon.jpg"
    Then the answer gives the number 3412
    And the agent ran no command

  Scenario: A fact of the photo quoted by its name
    When I ask "What is the name of the capital of the island in my lesson?" with the file "donnees/cours/lecon.jpg"
    Then the answer contains "Port-Ombelle"
    And the agent ran no command

  Scenario: A PDF of several pages
    When I ask "According to my sheet, in which year was the Treaty of Valmorin signed?" with the file "donnees/cours/fiche.pdf"
    Then the answer gives the number 1647
    And the agent ran no command

  # After a command, the amounts guard must not blame the model for a number read on the photo (no tool can show
  # it): it does not check a turn where the model sees a photo or a PDF.
  Scenario: A photo after a command
    Given the files of "donnees/kermesse"
    When I ask "First list my files with ls, then tell me how many metres high Mount Brumaral is according to my lesson." with the file "donnees/cours/lecon.jpg"
    Then the answer gives the number 3412
