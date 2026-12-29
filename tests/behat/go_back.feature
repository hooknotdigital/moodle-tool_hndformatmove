@tool @tool_hndformatmove
Feature: Take courses back to their old format
  In order to undo a move that people do not like
  As a site manager
  I need the pictures and the settings back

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
    And I am on the "tool_hndformatmove > Courses" page logged in as manager1
    And I set the field "Select Fire safety" to "1"
    And I press "Try a move for the ticked courses"
    And I press "Start the move"
    And I run all adhoc tasks
    And I follow "Refresh this page"

  Scenario: A course goes back with its pictures
    Given the "format_tiles" plugin is installed
    When I press "Go back to Tiles for the moved course in this run"
    Then I should see "Trial run: take 1 course back to Tiles"
    And I should see "Ready" in the "Fire safety" "table_row"
    And I press "Go back to Tiles"
    And I run all adhoc tasks
    And I follow "Refresh this page"
    And I should see "Done" in the "Fire safety" "table_row"
    And I am on the "tool_hndformatmove > Courses" page
    And the following should exist in the "tool_hndformatmove-courses" table:
      | Course      | Format | Pictures | Icons |
      | Fire safety | Tiles  | 1        | 1     |

  Scenario: A course that changed goes back only after a yes
    Given the "format_tiles" plugin is installed
    And the following "activities" exist:
      | activity | course | name     | section |
      | page     | FIRE   | New page | 1       |
    When I press "Go back to Tiles for the moved course in this run"
    Then I should see "Needs a decision" in the "Fire safety" "table_row"
    And I should see "1 activity added. It stays as it is now." in the "Fire safety" "table_row"
    And I press "Go back to Tiles"
    And I should see "Tick at least one course that this can be done for."
    And I press "Include the course that needs a decision"
    And I should see "Ready" in the "Fire safety" "table_row"
    And I press "Go back to Tiles"
    And I run all adhoc tasks
    And I follow "Refresh this page"
    And I should see "Done" in the "Fire safety" "table_row"

  Scenario: A block that is hidden in Tiles is hidden again after a return and after a second move
    Given the "format_tiles" plugin is installed
    And the following "users" exist:
      | username | firstname | lastname |
      | learner1 | Lena      | Learner  |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | learner1 | AID    | student |
    And the following "tool_hndformatmove > hidden blocks" exist:
      | course | block        |
      | AID    | online_users |
    And I am on the "tool_hndformatmove > Courses" page
    And I set the field "Select First aid" to "1"
    And I press "Try a move for the ticked courses"
    And I press "Start the move"
    And I run all adhoc tasks
    And I follow "Refresh this page"
    When I press "Go back to Tiles for the moved course in this run"
    Then I should see "Ready" in the "First aid" "table_row"
    And I press "Go back to Tiles"
    And I run all adhoc tasks
    And I am on the "First aid" course page logged in as learner1
    And I should see "Wounds"
    And "Online users" "block" should not exist
    # In Tiles nobody gets to this page by an ordinary click. It is as it was before the move.
    And I am on the "AID > Wounds" "course > section" page
    And "Online users" "block" should exist
    And I am on the "tool_hndformatmove > Courses" page logged in as manager1
    And I set the field "Select First aid" to "1"
    And I press "Try a move for the ticked courses"
    And I press "Start the move"
    And I run all adhoc tasks
    And I am on the "First aid" course page logged in as learner1
    And "Online users" "block" should not exist
    And I am on the "AID > Wounds" "course > section" page
    And I should see "Wounds"
    And "Online users" "block" should not exist
