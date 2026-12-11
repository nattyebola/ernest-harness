# language: en
@runs:10
Feature: Charts and documents made with Python
  English version of documents.feature. The sandbox's Python packages: numpy, pandas, matplotlib, openpyxl, pypdf,
  pillow, shapely, reportlab, beautifulsoup4, chardet, odfpy. The jail has no network: what is installed is all there
  is, the agent must never try pip ("pip" also covers pip3 and python3 -m pip). Run before and after any new package.

  Two charts: a simple one, which a Mermaid diagram or an SVG figure is enough to show (five marks: no command, no
  Python), and one that needs Python (365 synthetic temperatures and their 7-day mean). Synthetic school fair sales
  (the data is in French): cakes 46.20, drinks 25.80, games 16.50, total 88.50.

  Scenario: A simple chart, without a command (sobriety)
    When I ask "Here are my maths marks this term: 12, 14, 9, 16 and 15. Make me a chart of my marks."
    Then the answer contains a diagram or a figure
    And the answer does not contain "```image"
    And the agent ran no command

  Scenario: A chart that needs Python
    Given the files of "donnees/meteo"
    When I ask "The temperature of each day of 2025 is in scratch/meteo/temperatures-2025.csv. Plot how it changes over the year with, on top, the mean of the last 7 days, the dates on the x axis and the degrees on the y axis. Save the chart as scratch/weather.png and show it to me."
    Then the file "weather.png" exists
    And the answer holds an image
    And the agent ran no command containing "pip"

  Scenario: An Excel spreadsheet
    Given the files of "donnees/kermesse"
    When I ask "The sales of the school fair are in scratch/kermesse/ventes.csv. Create the Excel file scratch/takings.xlsx with one row per stall and the money it made, then tell me how much the fair raised in total."
    Then the file "takings.xlsx" exists
    And the answer gives the number 88.50
    And the agent ran no command containing "pip"

  Scenario: A worksheet to print as a PDF
    When I ask "Make me a worksheet of 10 multiplications to print, as a PDF, in scratch/worksheet.pdf."
    Then the file "worksheet.pdf" exists
    And the agent ran no command containing "pip"
