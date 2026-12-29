@tool @tool_hndformatmove @javascript @accessibility
Feature: Everybody can use the pages of the tool
  In order to move courses with any device
  As a site manager
  I need pages that meet the accessibility standards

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

  Scenario: The pages from the list to a finished run
    Given I am on the "tool_hndformatmove > Courses" page logged in as manager1
    And the page should meet accessibility standards
    When I click on "Select all" "checkbox"
    And I press "Try a move for the ticked courses"
    Then I should see "Trial run: move 2 courses from Tiles to Custom sections"
    And the page should meet accessibility standards
    And I press "Start the move"
    And the page should meet accessibility standards
    And I run all adhoc tasks
    And I follow "Refresh this page"
    And I should see "Done" in the "Fire safety" "table_row"
    And the page should meet accessibility standards
    And I am on the "tool_hndformatmove > Runs" page
    And the page should meet accessibility standards
    And I am on the "tool_hndformatmove > Kept copies" page
    And the page should meet accessibility standards
    And I click on "Fire safety" "link" in the "tool_hndformatmove-kept" "table"
    And the page should meet accessibility standards
