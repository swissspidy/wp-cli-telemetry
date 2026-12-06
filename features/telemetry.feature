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
          "type": "core"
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
