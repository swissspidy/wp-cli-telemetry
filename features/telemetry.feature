Feature: Manage and record anonymous WP-CLI telemetry

  Scenario: Inspect default telemetry status and rotate anonymous client ID
    Given an empty directory

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state wp telemetry status`
    Then STDOUT should be a table containing rows:
      | setting                 | value |
      | enabled                 | yes   |
      | transport               | otlp  |
      | otlp_signal             | traces |
      | delivery_mode           | async |
      | include_custom_commands | no    |
      | queued_events           | 0     |

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state OTEL_EXPORTER_OTLP_ENDPOINT=https://otlp.example.com OTEL_EXPORTER_OTLP_HEADERS=Authorization=Bearer%20super_secret_token_9876 wp telemetry status`
    Then STDOUT should be a table containing rows:
      | setting      | value                    |
      | status       | Active                   |
      | transport    | otlp                     |
      | endpoint     | https://otlp.example.com |
    And STDOUT should not contain:
      """
      super_secret_token_9876
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state wp telemetry reset-id`
    Then STDOUT should contain:
      """
      Success: Generated new anonymous client ID:
      """

  Scenario: Preview canonical and OTLP wire payloads without sending data
    Given an empty directory

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state wp telemetry preview --command="core update"`
    Then STDOUT should be JSON containing:
      """
      {
        "schema_version": 1,
        "event_name": "command_executed",
        "command": {
          "name": "core update",
          "root": "core",
          "origin": "bundled"
        }
      }
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state wp telemetry preview --command="plugin install" --wire`
    Then STDOUT should contain:
      """
      "resourceSpans"
      """
    And STDOUT should contain:
      """
      "wp plugin install"
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state WP_CLI_TELEMETRY_OTLP_SIGNAL=logs wp telemetry preview --command="plugin install" --wire`
    Then STDOUT should contain:
      """
      "resourceLogs"
      """
    And STDOUT should contain:
      """
      "wp_cli.command_executed"
      """

  Scenario: Enable, disable, and respect DO_NOT_TRACK when recording commands
    Given an empty directory

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state WP_CLI_TELEMETRY_TRANSPORT=file WP_CLI_TELEMETRY_ENDPOINT={RUN_DIR}/events.jsonl WP_CLI_TELEMETRY_MODE=sync wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty
    And the events.jsonl file should exist
    And the events.jsonl file should contain:
      """
      "name":"cli version"
      """
    And the events.jsonl file should contain:
      """
      "origin":"bundled"
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state wp telemetry disable`
    Then STDOUT should contain:
      """
      Success: Anonymous WP-CLI telemetry is disabled.
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state wp telemetry status`
    Then STDOUT should be a table containing rows:
      | setting | value |
      | enabled | no    |

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state WP_CLI_TELEMETRY_TRANSPORT=file WP_CLI_TELEMETRY_ENDPOINT={RUN_DIR}/after-disable.jsonl WP_CLI_TELEMETRY_MODE=sync wp cli version`
    Then the after-disable.jsonl file should not exist

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state wp telemetry enable`
    Then STDOUT should contain:
      """
      Success: Anonymous WP-CLI telemetry is enabled.
      """

    When I run `DO_NOT_TRACK=1 WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state WP_CLI_TELEMETRY_TRANSPORT=file WP_CLI_TELEMETRY_ENDPOINT={RUN_DIR}/dnt.jsonl WP_CLI_TELEMETRY_MODE=sync wp cli version`
    Then the dnt.jsonl file should not exist

  Scenario: Record local usage stats and audit log without an OTLP endpoint
    Given an empty directory

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/local-only wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/local-only wp help cli`
    Then STDERR should be empty

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/local-only wp telemetry stats`
    Then STDOUT should contain:
      """
      Total runs
      """
    And STDOUT should contain:
      """
      cli version
      """
    And STDOUT should contain:
      """
      Top Commands:
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/local-only wp telemetry log --format=json`
    Then STDOUT should contain:
      """
      "delivery_status": "local_only"
      """
    And STDOUT should contain:
      """
      "help_topic": "cli"
      """
    And STDOUT should contain:
      """
      "autocorrect_used": false
      """
    And STDOUT should not contain:
      """
      "outcome": "error"
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/local-only wp telemetry clear --history`
    Then STDOUT should contain:
      """
      Success: Cleared 2 local history event(s).
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/local-only wp telemetry stats`
    Then STDOUT should contain:
      """
      No local telemetry events recorded yet
      """

  Scenario: Record local usage stats using the JSONL fallback driver
    Given an empty directory

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/jsonl-state WP_CLI_TELEMETRY_HISTORY_DRIVER=jsonl wp cli version`
    Then STDOUT should contain:
      """
      WP-CLI
      """
    And STDERR should be empty
    And the jsonl-state/history.jsonl file should exist

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/jsonl-state WP_CLI_TELEMETRY_HISTORY_DRIVER=jsonl wp telemetry stats --format=json`
    Then STDOUT should be JSON containing:
      """
      {
        "driver": "jsonl",
        "total_runs": 1,
        "delivery": {
          "sent": 0,
          "queued": 0,
          "file": 0,
          "local_only": 1,
          "failed": 0
        }
      }
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/jsonl-state WP_CLI_TELEMETRY_HISTORY_DRIVER=jsonl wp telemetry log --command=cli --fields=command,origin,outcome,delivery`
    Then STDOUT should be a table containing rows:
      | command     | origin  | outcome | delivery   |
      | cli version | bundled | success | local_only |

  Scenario: Record WordPress command without leaking argument values
    Given a WP install

    # `wp core version` runs before WordPress loads, so telemetry must not trigger WP loading.
    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state WP_CLI_TELEMETRY_TRANSPORT=file WP_CLI_TELEMETRY_ENDPOINT={RUN_DIR}/wp-before-load.jsonl WP_CLI_TELEMETRY_MODE=sync wp core version`
    Then STDERR should be empty
    And the wp-before-load.jsonl file should exist
    And the wp-before-load.jsonl file should contain:
      """
      "name":"core version"
      """
    And the wp-before-load.jsonl file should contain:
      """
      "loaded":false
      """

    # `wp eval` loads WordPress; telemetry records WP metadata without leaking evaluated code.
    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/telemetry-state WP_CLI_TELEMETRY_TRANSPORT=file WP_CLI_TELEMETRY_ENDPOINT={RUN_DIR}/wp-after-load.jsonl WP_CLI_TELEMETRY_MODE=sync wp eval 'echo "super_secret_value_12345";'`
    Then STDOUT should contain:
      """
      super_secret_value_12345
      """
    And STDERR should be empty
    And the wp-after-load.jsonl file should exist
    And the wp-after-load.jsonl file should contain:
      """
      "name":"eval"
      """
    And the wp-after-load.jsonl file should contain:
      """
      "loaded":true
      """
    And the wp-after-load.jsonl file should not contain:
      """
      super_secret_value_12345
      """

  Scenario: Support explicit opt-in mode, local-only enablement, and OTEL_RESOURCE_ATTRIBUTES
    Given an empty directory

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 OTEL_RESOURCE_ATTRIBUTES="deployment.environment=staging,cloud.provider=acme-host" wp telemetry status`
    Then STDOUT should be a table containing rows:
      | setting             | value                                                     |
      | enabled             | no                                                        |
      | require_opt_in      | yes                                                       |
      | resource_attributes | deployment.environment=staging, cloud.provider=acme-host |

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 WP_CLI_TELEMETRY_TRANSPORT=file WP_CLI_TELEMETRY_ENDPOINT={RUN_DIR}/blocked-before-opt-in.jsonl WP_CLI_TELEMETRY_MODE=sync wp cli version`
    Then the blocked-before-opt-in.jsonl file should not exist

    When I try `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 WP_CLI_TELEMETRY_TRANSPORT=otlp wp telemetry enable --local-only`
    Then the return code should be 1
    And STDERR should contain:
      """
      Cannot enable `--local-only` while `WP_CLI_TELEMETRY_TRANSPORT` is set to "otlp"
      """

    When I try `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 WP_CLI_TELEMETRY_LOCAL_HISTORY=0 wp telemetry enable --local-only`
    Then the return code should be 0
    And STDOUT should contain:
      """
      Success: Anonymous WP-CLI telemetry is enabled in local-only mode
      """
    And STDERR should contain:
      """
      Local history is disabled by configuration
      """

    # Bare `wp telemetry enable` preserves a previously saved `--local-only` preference.
    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 wp telemetry enable`
    Then STDOUT should contain:
      """
      Success: Anonymous WP-CLI telemetry is enabled in local-only mode
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 wp telemetry status`
    Then STDOUT should be a table containing rows:
      | setting   | value |
      | enabled   | yes   |
      | transport | null  |

    When I try `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_API_KEY=secret-token wp telemetry enable --endpoint=http://collector.example.com`
    Then the return code should be 1
    And STDERR should contain:
      """
      Refusing to save an unencrypted `http://` endpoint
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 wp telemetry enable --endpoint=https://otlp.example.com`
    Then STDOUT should contain:
      """
      Success: Anonymous WP-CLI telemetry is enabled.
      """

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1 OTEL_RESOURCE_ATTRIBUTES="deployment.environment=production,cloud.provider=acme-host" wp telemetry status`
    Then STDOUT should be a table containing rows:
      | setting   | value                    |
      | enabled   | yes                      |
      | status    | Active                   |
      | transport | otlp                     |
      | endpoint  | https://otlp.example.com |

    When I run `WP_CLI_TELEMETRY_DIR={RUN_DIR}/opt-in-state OTEL_RESOURCE_ATTRIBUTES="deployment.environment=production,cloud.provider=acme-host" wp telemetry preview --command="cli version" --wire`
    Then STDOUT should contain:
      """
      "deployment.environment"
      """
    And STDOUT should contain:
      """
      "acme-host"
      """


