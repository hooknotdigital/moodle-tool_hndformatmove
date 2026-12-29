@tool @tool_hndformatmove
Feature: See which courses use which format
  In order to plan the way out of a course format
  As a site manager
  I need to see what each course would lose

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
    And the following "courses" exist:
      | fullname | shortname | format |
      | Weekly   | WEEKLY    | weeks  |

  Scenario: The list starts with the format to leave, and warns before somebody uninstalls it
    When I am on the "tool_hndformatmove > Courses" page logged in as manager1
    Then I should see "Do not uninstall Tiles while courses use it."
    And I should see "Courses with a safe copy: 0. Courses without one: 2."
    And the following should exist in the "tool_hndformatmove-courses" table:
      | Course      | Format | Sections | Pictures | Icons | Notes                     |
      | Fire safety | Tiles  | 3        | 1        | 1     | 1 section without a name  |
      | First aid   | Tiles  | 3        | 0        | 0     | 1 section without a name  |
    And I should not see "Weekly" in the "tool_hndformatmove-courses" "table"
    And I follow "Site administration"
    And I should see "Course format move"

  Scenario: The filters work together and can be cleared
    Given I am on the "tool_hndformatmove > Courses" page logged in as manager1
    When I set the following fields to these values:
      | Format | All   |
      | Name   | WEEK  |
    And I press "Filter"
    Then I should see "Weekly" in the "tool_hndformatmove-courses" "table"
    And I should not see "Fire safety" in the "tool_hndformatmove-courses" "table"
    And "Select Weekly" "checkbox" should not exist
    And I set the field "Show" to "With pictures or icons"
    And I press "Filter"
    And I should see "No courses match."
    And I follow "Clear the filters"
    And I should see "3 courses"
    And "Try a move for all 2 in this list" "button" should exist

  Scenario: Somebody who may only look sees no buttons
    Given the following "permission overrides" exist:
      | capability              | permission | role    | contextlevel | reference |
      | tool/hndformatmove:move | Prevent    | manager | System       |           |
    When I am on the "tool_hndformatmove > Courses" page logged in as manager1
    Then I should see "Fire safety" in the "tool_hndformatmove-courses" "table"
    And "Select Fire safety" "checkbox" should not exist
    And "Try a move for the ticked courses" "button" should not exist
    And I should see "Tiles" in the "tool_hndformatmove-courses" "table"

  Scenario: Somebody without the permission cannot open the page from the menu
    Given the following "permission overrides" exist:
      | capability              | permission | role    | contextlevel | reference |
      | tool/hndformatmove:view | Prevent    | manager | System       |           |
    When I log in as "manager1"
    And I follow "Site administration"
    Then I should not see "Course format move"
