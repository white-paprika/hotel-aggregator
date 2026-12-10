# health Specification

## Purpose
Runtime health probes that answer whether the system is healthy for the current runtime role, exposed over HTTP by the web runtime.

## Requirements

### Requirement: Health HTTP surface
The health endpoint SHALL return 200 with status `ok` and per-check details when all probes pass, and 503 with status `degraded` when a critical probe fails.

#### Scenario: All probes pass
- **WHEN** every probe for the runtime succeeds
- **THEN** the endpoint answers 200 with status `ok` and the check details

#### Scenario: A probe fails
- **WHEN** a critical probe fails
- **THEN** the endpoint answers 503 with status `degraded` and the failing check named in the body

### Requirement: Role-filtered probes
Each runtime SHALL run only the probes relevant to its role (web, worker, relay); probes for dependencies a role does not use SHALL be excluded.

#### Scenario: Broker probe only where the broker is used
- **WHEN** the health surface is queried on a runtime that does not use the message broker
- **THEN** no broker check appears in the check list

#### Scenario: Relay runtime includes its dependencies
- **WHEN** the health surface is queried on the relay runtime
- **THEN** the check list covers the relay's dependencies and nothing irrelevant

### Requirement: Probes degrade instead of crash
A probe SHALL catch its dependency failures and report them as check results; the health endpoint SHALL NOT return 500 because a dependency is unhealthy.

#### Scenario: Database unreachable
- **WHEN** the database cannot be reached
- **THEN** the endpoint answers 503 with the database check failed, never a 500
