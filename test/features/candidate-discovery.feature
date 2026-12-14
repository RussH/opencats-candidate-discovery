@security @candidateDiscoveryDisabled
Feature: Candidate Discovery defaults
  Scenario: A normal installation keeps the Job Order readable with Discovery disabled
    Given I am logged in with "READONLY" access level
    When I go to "/index.php?m=joborders&a=show&jobOrderID=40001"
    Then I should see "OpenCATS Tester"
    And I should not see "Find Candidates"

  Scenario: A disabled Discovery route denies direct access
    Given I am logged in with "EDIT" access level
    When I do GET request "index.php?m=joborders&a=findCandidates&jobOrderID=40001"
    Then the response should  contain "access to the action you're attempting to perform"
