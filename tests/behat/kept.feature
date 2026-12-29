@tool @tool_hndformatmove
Feature: Keep safe copies of what a format stores
  In order not to lose the pictures of a course
  As a site manager
  I need copies that I can look at and delete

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
    And I press "Take a safe copy of the ticked courses"
    And I press "Take the copies"
    And I run all adhoc tasks

  Scenario: A copy can be read, and the course stays as it was
    When I follow "Refresh this page"
    Then I should see "Done" in the "Fire safety" "table_row"
    And I am on the "tool_hndformatmove > Kept copies" page
    And the following should exist in the "tool_hndformatmove-kept" table:
      | Course      | Format | Pictures | Icons | State     |
      | Fire safety | Tiles  | 1        | 1     | Copy only |
    And I click on "Fire safety" "link" in the "tool_hndformatmove-kept" "table"
    And I should see "Alarms"
    And I should see "Icon: bell"
    And following "Open the picture" should download "79" bytes
    And I am on the "tool_hndformatmove > Courses" page
    And I should see "Copy, " in the "Fire safety" "table_row"

  Scenario: A copy is deleted only after a question
    Given I am on the "tool_hndformatmove > Kept copies" page
    And I click on "Fire safety" "link" in the "tool_hndformatmove-kept" "table"
    When I press "Delete this copy"
    Then I should see "Delete the copy of Fire safety?"
    And I press "Cancel"
    And I should see "Icon: bell"
    And I press "Delete this copy"
    And I press "Continue"
    And I should see "The copy was deleted."
    And I should see "No copies here."

  Scenario: Somebody who may only look can read a copy and not delete it
    Given the following "permission overrides" exist:
      | capability              | permission | role    | contextlevel | reference |
      | tool/hndformatmove:move | Prevent    | manager | System       |           |
    And I am on the "tool_hndformatmove > Kept copies" page
    When I click on "Fire safety" "link" in the "tool_hndformatmove-kept" "table"
    Then I should see "Icon: bell"
    And "Delete this copy" "button" should not exist
