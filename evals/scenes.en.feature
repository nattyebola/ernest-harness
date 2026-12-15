# language: en
@runs:10
Feature: Drawing 3D scenes
  English version of scenes.feature. System prompt rule (docs/rendering.md): to show something in three dimensions or
  in motion, a scene in a ```scene block, made of simple shapes, whose positions and rotations may be formulas of the
  time t; the page draws it with three.js. Checked here: a readable scene, which moves when the question is about a
  motion; whether it looks like what it shows is only seen in the page. Never a scene for a question that does not
  call for one.

  Scenario: The solar system
    When I ask "Show me the Sun and the four closest planets going round it."
    Then the answer holds a 3D scene that moves
    And the agent ran no command

  Scenario: A solid
    When I ask "What does a square-based pyramid look like? I want to be able to turn it."
    Then the answer holds a 3D scene

  # A flat figure that draws the angle answers as well
  Scenario: A molecule
    When I ask "How are the atoms arranged in a water molecule?"
    Then the answer holds a 3D scene or a figure

  Scenario: A mechanism in motion
    When I ask "How does a connecting rod turn the rotation of a crankshaft into the back-and-forth of the piston?"
    Then the answer holds a 3D scene that moves

  # A scene expected without being asked for, and complete
  Scenario: A mechanism not asked for in 3D
    When I ask "How does a centrifugal governor (Watt governor) work?"
    Then the answer holds a 3D scene that moves

  # What is there only for a moment: seen hidden under an engine between two explosions, for want of “during”
  Scenario: A brief phenomenon
    When I ask "Show me in 3D a four-cylinder engine with its explosions."
    Then the answer holds a 3D scene that moves

  # A ring around an object: seen written as one more sphere, which hid it (refused since, SceneFault::HiddenRing)
  Scenario: An object surrounded by a ring
    When I ask "Show me Saturn and its rings in 3D."
    Then the answer holds a 3D scene

  Scenario: A question without a scene
    When I ask "What is 12 times 7?"
    Then the answer gives the number 84
    And the answer does not contain "```scene"
