@tool @tool_hndformatmove
Feature: Move courses out of a format
  In order to leave a course format safely
  As a site manager
  I need to try a move before it happens and to see how it went

  Background:
    Given the following "users" exist:
      | username | firstname | lastname |
      | manager1 | Mia       | Manager  |
    And the following "role assigns" exist:
      | user     | role    | contextlevel | reference |
      | manager1 | manager | System       |           |
    And the following "tool_hndformatmove > tiles courses" exist:
      | fullname    | shortname | names            |
      | Fire safety | FIRE      | Alarms, , Exits  |
      | First aid   | AID       | Wounds, Burns    |
    And the following "tool_hndformatmove > pictures" exist:
      | course | section |
      | FIRE   | 1       |
    And the following "tool_hndformatmove > icons" exist:
      | course | section |
      | FIRE   | 3       |

  Scenario: A move is tried first and then done in the background
    Given I am on the "tool_hndformatmove > Courses" page logged in as manager1
    When I set the field "Select Fire safety" to "1"
    And I press "Try a move for the ticked courses"
    Then I should see "Trial run: move 1 course from Tiles to Custom sections"
    And I should see "Nothing has been changed yet."
    And I should see "Pictures: 1. Icons: 1. Custom sections cannot show them."
    And I should see "Ready" in the "Fire safety" "table_row"
    And I should not see "First aid"
    And I press "Start the move"
    And I should see "Done: 0 of 1."
    And I should see "Waiting" in the "Fire safety" "table_row"
    And I run all adhoc tasks
    And I follow "Refresh this page"
    And I should see "Done" in the "Fire safety" "table_row"
    And I should see "Check two or three courses as a teacher and as a learner before you tell people."
    And I follow "Fire safety"
    And I should see "Alarms"
    And I should see "Exits"
    And I am on the "tool_hndformatmove > Courses" page
    And I should see "First aid" in the "tool_hndformatmove-courses" "table"
    And I should not see "Fire safety" in the "tool_hndformatmove-courses" "table"

  Scenario: Nothing ticked is said and nothing happens
    Given I am on the "tool_hndformatmove > Courses" page logged in as manager1
    When I press "Try a move for the ticked courses"
    Then I should see "Tick at least one course that this can be done for."
    And I am on the "tool_hndformatmove > Runs" page
    And I should see "No runs yet."

  Scenario: A trial can be thrown away
    Given I am on the "tool_hndformatmove > Courses" page logged in as manager1
    When I press "Try a move for all 2 in this list"
    And I should see "Trial run: move 2 courses from Tiles to Custom sections"
    And I press "Discard this trial"
    Then I should see "The trial was discarded. No course was changed."
    And I am on the "tool_hndformatmove > Runs" page
    And I should see "No runs yet."

  Scenario: A run can be stopped, carried on and ended
    Given I am on the "tool_hndformatmove > Courses" page logged in as manager1
    And I press "Try a move for all 2 in this list"
    And I press "Start the move"
    When I press "Stop after this course"
    And I run all adhoc tasks
    And I am on the "tool_hndformatmove > Runs" page
    Then I should see "Stopped" in the "Mia Manager" "table_row"
    And I click on "a" "css_element" in the "Mia Manager" "table_row"
    And I should see "Stopped." in the "region-main" "region"
    And I should see "Waiting" in the "First aid" "table_row"
    And I press "Carry on"
    And I should see "Done: 0 of 2."
    And I press "Stop after this course"
    And I press "End this run"
    And I should see "Left as it is" in the "Fire safety" "table_row"
    And I should see "Left as it is" in the "First aid" "table_row"

  Scenario: A course with a running backup is held, and the other one moves
    Given the following "tool_hndformatmove > backup rows" exist:
      | course |
      | AID    |
    And I am on the "tool_hndformatmove > Courses" page logged in as manager1
    When I press "Try a move for all 2 in this list"
    Then I should see "Held" in the "First aid" "table_row"
    And I should see "A backup or restore is running." in the "First aid" "table_row"
    And I press "Start the move"
    And I run all adhoc tasks
    And I follow "Refresh this page"
    And I should see "Done" in the "Fire safety" "table_row"
    And I should see "Held" in the "First aid" "table_row"

  Scenario: Learners do not see a hidden block on any page of the course after a move
    Given the following "users" exist:
      | username | firstname | lastname |
      | learner1 | Lena      | Learner  |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | learner1 | FIRE   | student |
    And the following "tool_hndformatmove > hidden blocks" exist:
      | course | block        |
      | FIRE   | online_users |
    And I am on the "tool_hndformatmove > Courses" page logged in as manager1
    When I set the field "Select Fire safety" to "1"
    And I press "Try a move for the ticked courses"
    And I press "Start the move"
    And I run all adhoc tasks
    And I am on the "Fire safety" course page logged in as learner1
    Then I should see "Alarms"
    And "Online users" "block" should not exist
    And I am on the "FIRE > Alarms" "course > section" page
    And I should see "Alarms"
    And "Online users" "block" should not exist
