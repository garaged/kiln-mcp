#!/bin/sh
set -eu

wp_path=/var/www/html

wp core is-installed --allow-root --path="$wp_path"
wp plugin is-active mcp-adapter --allow-root --path="$wp_path"
wp plugin is-active kiln-mcp --allow-root --path="$wp_path"

if [ "$( wp option get home --allow-root --path="$wp_path" )" != "http://$KILN_MCP_PUBLIC_HOST" ]; then
    echo "Kiln test site URL must use the host-visible loopback address." >&2
    exit 1
fi

stdio_diagnostics="$( mktemp )"
stdio_response="$(
    printf '%s\n' \
        '{"jsonrpc":"2.0","id":7,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"kiln-mcp-test","version":"1.0.0"}}}' \
        '{"jsonrpc":"2.0","method":"notifications/initialized","params":{}}' \
        '{"jsonrpc":"2.0","id":8,"method":"tools/list","params":{}}' | \
        wp mcp-adapter serve --allow-root --path="$wp_path" --server=kiln-mcp --user=kiln-admin 2>"$stdio_diagnostics"
)"
if ! printf '%s' "$stdio_response" | php -r '
$lines = preg_split( "/\\R/", trim( stream_get_contents( STDIN ) ) );
foreach ( $lines as $line ) {
    $response = json_decode( $line, true );
    if ( is_array( $response ) && 8 === ( $response["id"] ?? null ) && isset( $response["result"]["tools"] ) && is_array( $response["result"]["tools"] ) ) {
        exit( 0 );
    }
}
exit( 1 );
'; then
    cat "$stdio_diagnostics" >&2
    rm -f "$stdio_diagnostics"
    echo "Kiln M8 STDIO transport did not return a JSON-RPC tools response." >&2
    exit 1
fi
rm -f "$stdio_diagnostics"

http_password="$( wp user application-password create kiln-author "Kiln M8 disposable HTTP test" --porcelain --allow-root --path="$wp_path" | tr -d ' ' )"
subscriber_http_password="$( wp user application-password create kiln-subscriber "Kiln M8 disposable HTTP test" --porcelain --allow-root --path="$wp_path" | tr -d ' ' )"
if ! KILN_MCP_HTTP_PASSWORD="$http_password" KILN_MCP_SUBSCRIBER_HTTP_PASSWORD="$subscriber_http_password" php <<'PHP'
<?php
declare(strict_types=1);

const KILN_MCP_HTTP_ENDPOINT = 'http://wordpress/?rest_route=/kiln-mcp/mcp';
const KILN_MCP_PROTOCOL_VERSION = '2025-11-25';

function kiln_mcp_http_host(): string {
    $host = getenv( 'KILN_MCP_PUBLIC_HOST' );

    return is_string( $host ) && '' !== $host ? $host : '127.0.0.1:8080';
}

function kiln_mcp_http_request( ?string $authorization, array $message, ?string $session_id = null ): array {
    $headers = array(
        'Content-Type: application/json',
        'Accept: application/json, text/event-stream',
        'Host: ' . kiln_mcp_http_host(),
    );
    if ( null !== $authorization ) {
        $headers[] = 'Authorization: ' . $authorization;
    }
    if ( null !== $session_id ) {
        $headers[] = 'Mcp-Session-Id: ' . $session_id;
        $headers[] = 'MCP-Protocol-Version: ' . KILN_MCP_PROTOCOL_VERSION;
    }

    $context = stream_context_create(
        array(
            'http' => array(
                'method'        => 'POST',
                'header'        => implode( "\r\n", $headers ),
                'content'       => json_encode( $message, JSON_THROW_ON_ERROR ),
                'ignore_errors' => true,
                'timeout'       => 10,
            ),
        )
    );

    $body = file_get_contents( KILN_MCP_HTTP_ENDPOINT, false, $context );
    return array( $body, $http_response_header ?? array() );
}

function kiln_mcp_http_raw_request( string $authorization, string $payload, string $session_id ): array {
    $context = stream_context_create(
        array(
            'http' => array(
                'method'        => 'POST',
                'header'        => implode( "\r\n", array(
                    'Content-Type: application/json',
                    'Accept: application/json, text/event-stream',
                    'Host: ' . kiln_mcp_http_host(),
                    'Authorization: ' . $authorization,
                    'Mcp-Session-Id: ' . $session_id,
                    'MCP-Protocol-Version: ' . KILN_MCP_PROTOCOL_VERSION,
                ) ),
                'content'       => $payload,
                'ignore_errors' => true,
                'timeout'       => 10,
            ),
        )
    );

    $body = file_get_contents( KILN_MCP_HTTP_ENDPOINT, false, $context );
    return array( $body, $http_response_header ?? array() );
}

function kiln_mcp_is_success( mixed $status ): bool {
    return is_string( $status ) && str_starts_with( $status, 'HTTP/1.1 2' );
}

function kiln_mcp_session_id( array $headers ): ?string {
    foreach ( $headers as $header ) {
        if ( str_starts_with( strtolower( $header ), 'mcp-session-id:' ) ) {
            $session_id = trim( substr( $header, strlen( 'mcp-session-id:' ) ) );
            return '' === $session_id ? null : $session_id;
        }
    }

    return null;
}

function kiln_mcp_initialize_message( int $id ): array {
    return array(
        'jsonrpc' => '2.0',
        'id'      => $id,
        'method'  => 'initialize',
        'params'  => array(
            'protocolVersion' => KILN_MCP_PROTOCOL_VERSION,
            'capabilities'    => new stdClass(),
            'clientInfo'      => array( 'name' => 'kiln-mcp-test', 'version' => '1.0.0' ),
        ),
    );
}

$protocol_started_at = microtime( true );

list( $unauthenticated_body, $unauthenticated_headers ) = kiln_mcp_http_request( null, kiln_mcp_initialize_message( 9 ) );
$unauthenticated_status = $unauthenticated_headers[0] ?? '';
if ( ! is_string( $unauthenticated_status ) || ! str_starts_with( $unauthenticated_status, 'HTTP/1.1 4' ) ) {
    file_put_contents( "php://stderr", 'Kiln M8 unauthenticated HTTP initialization was not refused.' . PHP_EOL );
    exit( 1 );
}
foreach ( $unauthenticated_headers as $header ) {
    if ( 'access-control-allow-origin: *' === strtolower( $header ) ) {
        file_put_contents( "php://stderr", 'Kiln M8 emitted a wildcard CORS response header.' . PHP_EOL );
        exit( 1 );
    }
}

$password = getenv( 'KILN_MCP_HTTP_PASSWORD' );
$subscriber_password = getenv( 'KILN_MCP_SUBSCRIBER_HTTP_PASSWORD' );
if ( ! is_string( $password ) || '' === $password || ! is_string( $subscriber_password ) || '' === $subscriber_password ) {
    exit( 1 );
}
$authorization = 'Basic ' . base64_encode( 'kiln-author:' . $password );
list( $initialize_body, $initialize_headers ) = kiln_mcp_http_request( $authorization, kiln_mcp_initialize_message( 10 ) );
$initialize_status = $initialize_headers[0] ?? '';
$initialize_response = is_string( $initialize_body ) ? json_decode( $initialize_body, true ) : null;
$session_id = kiln_mcp_session_id( $initialize_headers );
if ( ! kiln_mcp_is_success( $initialize_status ) || ! is_array( $initialize_response ) || 10 !== ( $initialize_response['id'] ?? null ) || ! isset( $initialize_response['result'] ) || null === $session_id ) {
    file_put_contents( "php://stderr", 'Kiln M8 authenticated HTTP initialization did not return a session.' . PHP_EOL );
    exit( 1 );
}

list( $notification_body, $notification_headers ) = kiln_mcp_http_request(
    $authorization,
    array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => new stdClass() ),
    $session_id
);
if ( ! kiln_mcp_is_success( $notification_headers[0] ?? '' ) ) {
    file_put_contents( "php://stderr", 'Kiln M8 authenticated HTTP initialized notification was refused.' . PHP_EOL );
    exit( 1 );
}

list( $tools_body, $tools_headers ) = kiln_mcp_http_request(
    $authorization,
    array( 'jsonrpc' => '2.0', 'id' => 11, 'method' => 'tools/list', 'params' => new stdClass() ),
    $session_id
);
$tools_response = is_string( $tools_body ) ? json_decode( $tools_body, true ) : null;
$tool_names = array();
$health_tool_has_schema = false;
if ( is_array( $tools_response['result']['tools'] ?? null ) ) {
    foreach ( $tools_response['result']['tools'] as $tool ) {
        if ( is_array( $tool ) && isset( $tool['name'] ) && is_string( $tool['name'] ) ) {
            $tool_names[] = $tool['name'];
            if ( 'kiln-site-health-summary' === $tool['name'] && is_array( $tool['inputSchema'] ?? null ) ) {
                $health_tool_has_schema = true;
            }
        }
    }
}
if ( ! kiln_mcp_is_success( $tools_headers[0] ?? '' ) || ! is_array( $tools_response ) || 11 !== ( $tools_response['id'] ?? null ) || ! in_array( 'kiln-site-health-summary', $tool_names, true ) || ! $health_tool_has_schema || in_array( 'mcp-adapter-discover-abilities', $tool_names, true ) ) {
    file_put_contents( "php://stderr", 'Kiln M8 HTTP tool discovery did not preserve the dedicated allow-list.' . PHP_EOL );
    exit( 1 );
}

list( $missing_session_body, $missing_session_headers ) = kiln_mcp_http_request(
    $authorization,
    array( 'jsonrpc' => '2.0', 'id' => 12, 'method' => 'tools/list', 'params' => new stdClass() )
);
$missing_session_status = $missing_session_headers[0] ?? '';
if ( ! is_string( $missing_session_status ) || ! str_starts_with( $missing_session_status, 'HTTP/1.1 4' ) ) {
    file_put_contents( "php://stderr", 'Kiln M8 accepted an HTTP tool request without a session.' . PHP_EOL );
    exit( 1 );
}

list( $call_body, $call_headers ) = kiln_mcp_http_request(
    $authorization,
    array(
        'jsonrpc' => '2.0',
        'id'      => 13,
        'method'  => 'tools/call',
        'params'  => array( 'name' => 'kiln-site-health-summary', 'arguments' => new stdClass() ),
    ),
    $session_id
);
$call_response = is_string( $call_body ) ? json_decode( $call_body, true ) : null;
if ( ! kiln_mcp_is_success( $call_headers[0] ?? '' ) || ! is_array( $call_response ) || 13 !== ( $call_response['id'] ?? null ) || ! isset( $call_response['result'] ) ) {
    file_put_contents( "php://stderr", 'Kiln M8 authenticated HTTP tool execution did not return a result.' . PHP_EOL );
    exit( 1 );
}
if ( strlen( $tools_body ) > 131072 || strlen( $call_body ) > 32768 ) {
    file_put_contents( "php://stderr", 'Kiln M8 HTTP protocol response exceeded its disposable fixture budget.' . PHP_EOL );
    exit( 1 );
}

list( $malformed_body, $malformed_headers ) = kiln_mcp_http_raw_request(
    $authorization,
    '{"jsonrpc":"2.0","id":14,"method":',
    $session_id
);
$malformed_status = $malformed_headers[0] ?? '';
if ( ! is_string( $malformed_status ) || ! str_starts_with( $malformed_status, 'HTTP/1.1 4' ) ) {
    file_put_contents( "php://stderr", 'Kiln M8 malformed HTTP JSON-RPC request was not refused.' . PHP_EOL );
    exit( 1 );
}

$subscriber_authorization = 'Basic ' . base64_encode( 'kiln-subscriber:' . $subscriber_password );
list( $subscriber_body, $subscriber_headers ) = kiln_mcp_http_request( $subscriber_authorization, kiln_mcp_initialize_message( 12 ) );
$subscriber_status = $subscriber_headers[0] ?? '';
if ( ! is_string( $subscriber_status ) || ! str_starts_with( $subscriber_status, 'HTTP/1.1 4' ) ) {
    file_put_contents( "php://stderr", 'Kiln M8 subscriber HTTP initialization was not refused.' . PHP_EOL );
    exit( 1 );
}
if ( microtime( true ) - $protocol_started_at > 15.0 ) {
    file_put_contents( "php://stderr", 'Kiln M8 HTTP protocol fixture exceeded its elapsed-time budget.' . PHP_EOL );
    exit( 1 );
}
PHP
then
    echo "Kiln M8 HTTP transport did not satisfy its authenticated contract." >&2
    exit 1
fi

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$ability = wp_get_ability( "kiln/site-health-summary" );
if ( null === $ability ) {
    file_put_contents( "php://stderr", "Kiln site health summary was not registered.\n" );
    exit( 1 );
}

$result = $ability->execute( array() );
if ( is_wp_error( $result ) ) {
    file_put_contents( "php://stderr", "Administrator could not execute Kiln site health summary.\n" );
    exit( 1 );
}

$expected_keys = array(
    "kiln_version",
    "wordpress_version",
    "php_version",
    "is_multisite",
    "active_theme_stylesheet",
    "status",
);
if ( $expected_keys !== array_keys( $result ) || "available" !== $result["status"] ) {
    file_put_contents( "php://stderr", "Kiln site health summary returned an unexpected contract.\n" );
    exit( 1 );
}
'


wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$ability = wp_get_ability( "kiln-ext/fixture--facts" );
$result = null === $ability ? null : $ability->execute( array() );
if ( is_wp_error( $result ) || array( "status" ) !== array_keys( $result ) || "available" !== $result["status"] ) {
    file_put_contents( "php://stderr", "Administrator could not execute the admitted M7 extension.\\n" );
    exit( 1 );
}

if ( null !== wp_get_ability( "kiln-ext/failed-fixture--partial" ) ) {
    file_put_contents( "php://stderr", "A throwing M7 extension admitted a partial ability.\\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-author '
$ability = wp_get_ability( "kiln/list-posts" );
if ( null === $ability ) {
    file_put_contents( "php://stderr", "Kiln post discovery was not registered.\n" );
    exit( 1 );
}

$published = $ability->execute(
    array(
        "status" => "publish",
        "limit"  => 20,
        "page"   => 1,
    )
);
$drafts = $ability->execute(
    array(
        "status" => "draft",
        "limit"  => 20,
        "page"   => 1,
    )
);

if ( is_wp_error( $published ) ) {
    file_put_contents( "php://stderr", "Author could not list published posts: " . $published->get_error_code() . ": " . $published->get_error_message() . "\n" );
    exit( 1 );
}
if ( is_wp_error( $drafts ) ) {
    file_put_contents( "php://stderr", "Author could not list drafts: " . $drafts->get_error_code() . ": " . $drafts->get_error_message() . "\n" );
    exit( 1 );
}

$expected_item_keys = array( "id", "title", "status", "modified_at", "permalink" );
if ( count( $published["items"] ) > 20 || count( $drafts["items"] ) > 20 ) {
    file_put_contents( "php://stderr", "Kiln post discovery exceeded its result bound.\n" );
    exit( 1 );
}

$draft_titles = array();
foreach ( array_merge( $published["items"], $drafts["items"] ) as $item ) {
    if ( $expected_item_keys !== array_keys( $item ) ) {
        file_put_contents( "php://stderr", "Kiln post discovery returned an unexpected item contract.\n" );
        exit( 1 );
    }

    if ( "private" === $item["status"] || false !== strpos( $item["title"], "Kiln private fixture" ) ) {
        file_put_contents( "php://stderr", "Kiln post discovery exposed a private post.\n" );
        exit( 1 );
    }
}
foreach ( $drafts["items"] as $item ) {
    $draft_titles[] = $item["title"];
}
if ( ! in_array( "Kiln author draft fixture", $draft_titles, true ) || in_array( "Kiln admin draft fixture", $draft_titles, true ) ) {
    file_put_contents( "php://stderr", "Author draft discovery did not enforce ownership.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$ability = wp_get_ability( "kiln/read-post" );
$post_id = (int) get_option( "kiln_mcp_fixture_published_id" );
$result  = null === $ability ? null : $ability->execute( array( "post_id" => $post_id ) );
$expected_keys = array( "id", "title", "status", "modified_at", "modified_token", "permalink", "content_text", "content_truncated", "untrusted_data_notice" );

if ( is_wp_error( $result ) || $expected_keys !== array_keys( $result ) || $post_id !== $result["id"] || false !== strpos( $result["content_text"], "<" ) || false !== strpos( $result["content_text"], "[gallery]" ) || true !== str_contains( $result["untrusted_data_notice"], "untrusted data" ) ) {
    file_put_contents( "php://stderr", "Kiln post read did not return the required redacted contract.\n" );
    exit( 1 );
}

$private_id = (int) get_option( "kiln_mcp_fixture_private_id" );
$private_result = $ability->execute( array( "post_id" => $private_id ) );
if ( ! is_wp_error( $private_result ) ) {
    file_put_contents( "php://stderr", "Kiln post read exposed a private post.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-author '
$ability = wp_get_ability( "kiln/read-post" );
$own_id  = (int) get_option( "kiln_mcp_fixture_author_draft_id" );
$result  = null === $ability ? null : $ability->execute( array( "post_id" => $own_id ) );
if ( is_wp_error( $result ) || $own_id !== $result["id"] ) {
    file_put_contents( "php://stderr", "Author could not read an owned draft.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-author '
$create = wp_get_ability( "kiln/create-post-draft" );
$update = wp_get_ability( "kiln/update-post-draft" );
if ( null === $create || null === $update ) {
    file_put_contents( "php://stderr", "Kiln M4 draft authoring abilities were not registered.\\n" );
    exit( 1 );
}

$created = $create->execute(
    array(
        "title"   => "Kiln author created draft",
        "content" => "First authoring body",
    )
);
$expected_keys = array( "id", "title", "status", "modified_at", "modified_token", "permalink" );
if ( is_wp_error( $created ) || $expected_keys !== array_keys( $created ) || "draft" !== $created["status"] || get_current_user_id() !== (int) get_post_field( "post_author", $created["id"] ) ) {
    file_put_contents( "php://stderr", "Author could not create an owned Kiln draft.\\n" );
    exit( 1 );
}

$updated = $update->execute(
    array(
        "post_id"                 => $created["id"],
        "expected_modified_token" => $created["modified_token"],
        "title"                   => "Kiln author updated draft",
        "content"                 => "Second authoring body",
    )
);
if ( is_wp_error( $updated ) || "draft" !== $updated["status"] || $created["modified_token"] === $updated["modified_token"] ) {
    file_put_contents( "php://stderr", "Author could not update a current draft version.\\n" );
    exit( 1 );
}

$stale = $update->execute(
    array(
        "post_id"                 => $created["id"],
        "expected_modified_token" => $created["modified_token"],
        "title"                   => "This stale write must not apply",
        "content"                 => "This stale body must not apply",
    )
);
if ( ! is_wp_error( $stale ) || "Kiln author updated draft" !== get_post_field( "post_title", $created["id"] ) ) {
    file_put_contents( "php://stderr", "Kiln draft authoring did not refuse a stale update.\\n" );
    exit( 1 );
}

$invalid = $create->execute(
    array(
        "title"   => "Unsafe draft",
        "content" => "<script>alert(1)</script>",
    )
);
if ( ! is_wp_error( $invalid ) ) {
    file_put_contents( "php://stderr", "Kiln draft authoring accepted markup-like content.\\n" );
    exit( 1 );
}

update_option( "kiln_mcp_m4_author_draft_id", $created["id"], false );
'

wp eval --allow-root --path="$wp_path" --user=kiln-editor '
$read   = wp_get_ability( "kiln/read-post" );
$update = wp_get_ability( "kiln/update-post-draft" );
$post_id = (int) get_option( "kiln_mcp_m4_author_draft_id" );
$current = null === $read ? null : $read->execute( array( "post_id" => $post_id ) );
$updated = null === $update || is_wp_error( $current ) ? null : $update->execute(
    array(
        "post_id"                 => $post_id,
        "expected_modified_token" => $current["modified_token"],
        "title"                   => "Kiln editor updated draft",
        "content"                 => "Editor authoring body",
    )
);
if ( is_wp_error( $current ) || is_wp_error( $updated ) || "draft" !== $updated["status"] || "Kiln editor updated draft" !== get_post_field( "post_title", $post_id ) ) {
    file_put_contents( "php://stderr", "Editor could not update an admitted author draft.\\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-author '
$create   = wp_get_ability( "kiln/create-post-draft" );
$publish  = wp_get_ability( "kiln/publish-post" );
$schedule = wp_get_ability( "kiln/schedule-post-publication" );
$trash    = wp_get_ability( "kiln/trash-post" );
$restore  = wp_get_ability( "kiln/restore-post" );
$store    = new \KilnMcp\Infrastructure\WordPress\WorkflowApprovalStore();

if ( null === $create || null === $publish || null === $schedule || null === $trash || null === $restore ) {
    file_put_contents( "php://stderr", "Kiln M5 workflow abilities were not registered.\n" );
    exit( 1 );
}

$published_draft = $create->execute(
    array(
        "title"   => "Kiln M5 publish fixture",
        "content" => "Publish fixture body",
    )
);
if ( is_wp_error( $published_draft ) ) {
    file_put_contents( "php://stderr", "Could not create the M5 publish fixture.\n" );
    exit( 1 );
}

$publish_approval = $store->issue( "publish", $published_draft["id"], $published_draft["modified_token"] );
$published = $publish->execute(
    array(
        "post_id"                 => $published_draft["id"],
        "expected_modified_token" => $published_draft["modified_token"],
        "approval_token"          => $publish_approval,
    )
);
$expected_keys = array( "id", "title", "status", "modified_at", "modified_token", "permalink" );
if ( is_wp_error( $published ) || $expected_keys !== array_keys( $published ) || "publish" !== $published["status"] || $published_draft["modified_token"] === $published["modified_token"] ) {
    file_put_contents( "php://stderr", "Kiln M5 did not publish one approved current draft.\n" );
    exit( 1 );
}

$publish_replay = $publish->execute(
    array(
        "post_id"                 => $published_draft["id"],
        "expected_modified_token" => $published_draft["modified_token"],
        "approval_token"          => $publish_approval,
    )
);
if ( ! is_wp_error( $publish_replay ) || "publish" !== get_post_status( $published_draft["id"] ) ) {
    file_put_contents( "php://stderr", "Kiln M5 did not refuse approval replay.\n" );
    exit( 1 );
}

$trash_approval = $store->issue( "trash", $published["id"], $published["modified_token"] );
$trashed = $trash->execute(
    array(
        "post_id"                 => $published["id"],
        "expected_modified_token" => $published["modified_token"],
        "approval_token"          => $trash_approval,
    )
);
if ( is_wp_error( $trashed ) || "trash" !== $trashed["status"] ) {
    file_put_contents( "php://stderr", "Kiln M5 did not trash an approved published post.\n" );
    exit( 1 );
}

$restore_approval = $store->issue( "restore", $trashed["id"], $trashed["modified_token"] );
$restored = $restore->execute(
    array(
        "post_id"                 => $trashed["id"],
        "expected_modified_token" => $trashed["modified_token"],
        "approval_token"          => $restore_approval,
    )
);
if ( is_wp_error( $restored ) || "draft" !== $restored["status"] ) {
    file_put_contents( "php://stderr", "Kiln M5 did not restore an approved trashed post as a draft.\n" );
    exit( 1 );
}

$scheduled_draft = $create->execute(
    array(
        "title"   => "Kiln M5 schedule fixture",
        "content" => "Schedule fixture body",
    )
);
$publish_at = gmdate( "c", time() + HOUR_IN_SECONDS );
$schedule_approval = $store->issue( "schedule", $scheduled_draft["id"], $scheduled_draft["modified_token"] );
$scheduled = $schedule->execute(
    array(
        "post_id"                 => $scheduled_draft["id"],
        "expected_modified_token" => $scheduled_draft["modified_token"],
        "approval_token"          => $schedule_approval,
        "publish_at"              => $publish_at,
    )
);
if ( is_wp_error( $scheduled ) || "future" !== $scheduled["status"] || get_post_time( "c", true, $scheduled["id"] ) !== $publish_at ) {
    file_put_contents( "php://stderr", "Kiln M5 did not schedule one approved draft at the requested UTC time.\n" );
    exit( 1 );
}

$records = get_option( "kiln_mcp_workflow_approvals", array() );
if ( ! is_array( $records ) || false !== strpos( serialize( $records ), $publish_approval ) ) {
    file_put_contents( "php://stderr", "Kiln M5 approval storage retained a raw approval token.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$abilities = array(
    "kiln/list-supported-post-types",
    "kiln/list-supported-taxonomies",
    "kiln/list-navigation-menus",
    "kiln/list-categories",
    "kiln/list-tags",
    "kiln/create-category",
    "kiln/create-tag",
);
foreach ( $abilities as $ability_name ) {
    if ( null === wp_get_ability( $ability_name ) ) {
        file_put_contents( "php://stderr", "Kiln M6 ability was not registered: " . $ability_name . "\n" );
        exit( 1 );
    }
}

$post_types = wp_get_ability( "kiln/list-supported-post-types" )->execute( array() );
$taxonomies = wp_get_ability( "kiln/list-supported-taxonomies" )->execute( array() );
$menus = wp_get_ability( "kiln/list-navigation-menus" )->execute( array() );
$categories = wp_get_ability( "kiln/list-categories" )->execute( array( "limit" => 20, "page" => 1 ) );
$tags = wp_get_ability( "kiln/list-tags" )->execute( array( "limit" => 20, "page" => 1 ) );

foreach ( array( $post_types, $taxonomies, $menus, $categories, $tags ) as $result ) {
    if ( is_wp_error( $result ) || array( "items" ) !== array_keys( $result ) || count( $result["items"] ) > 20 ) {
        file_put_contents( "php://stderr", "Kiln M6 discovery did not return its bounded list contract.\n" );
        exit( 1 );
    }
}
foreach ( $post_types["items"] as $item ) {
    if ( array( "name", "label", "hierarchical" ) !== array_keys( $item ) ) {
        file_put_contents( "php://stderr", "Kiln M6 post-type discovery leaked an unexpected field.\n" );
        exit( 1 );
    }
}
foreach ( $taxonomies["items"] as $item ) {
    if ( array( "name", "label", "hierarchical" ) !== array_keys( $item ) ) {
        file_put_contents( "php://stderr", "Kiln M6 taxonomy discovery leaked an unexpected field.\n" );
        exit( 1 );
    }
}
foreach ( $menus["items"] as $item ) {
    if ( array( "id", "name", "item_count" ) !== array_keys( $item ) ) {
        file_put_contents( "php://stderr", "Kiln M6 menu discovery leaked items, URLs, or locations.\n" );
        exit( 1 );
    }
}
foreach ( array_merge( $categories["items"], $tags["items"] ) as $item ) {
    if ( array( "id", "name", "taxonomy", "parent_id", "count" ) !== array_keys( $item ) ) {
        file_put_contents( "php://stderr", "Kiln M6 term discovery leaked an unexpected field.\n" );
        exit( 1 );
    }
}

$create_category = wp_get_ability( "kiln/create-category" );
$create_tag      = wp_get_ability( "kiln/create-tag" );
$root = $create_category->execute( array( "name" => "Kiln M6 root", "parent_id" => 0 ) );
if ( is_wp_error( $root ) || "category" !== $root["taxonomy"] || 0 !== $root["parent_id"] ) {
    file_put_contents( "php://stderr", "Kiln M6 could not seed one root category.\n" );
    exit( 1 );
}
$root_replay = $create_category->execute( array( "name" => "Kiln M6 root", "parent_id" => 0 ) );
if ( is_wp_error( $root_replay ) || $root["id"] !== $root_replay["id"] ) {
    file_put_contents( "php://stderr", "Kiln M6 category seeding was not idempotent.\n" );
    exit( 1 );
}
$child = $create_category->execute( array( "name" => "Kiln M6 child", "parent_id" => $root["id"] ) );
if ( is_wp_error( $child ) || $root["id"] !== $child["parent_id"] ) {
    file_put_contents( "php://stderr", "Kiln M6 could not seed one admitted child category.\n" );
    exit( 1 );
}
$tag = $create_tag->execute( array( "name" => "Kiln M6 tag" ) );
$tag_replay = $create_tag->execute( array( "name" => "Kiln M6 tag" ) );
if ( is_wp_error( $tag ) || is_wp_error( $tag_replay ) || "post_tag" !== $tag["taxonomy"] || $tag["id"] !== $tag_replay["id"] ) {
    file_put_contents( "php://stderr", "Kiln M6 tag seeding was not idempotent.\n" );
    exit( 1 );
}

foreach ( array(
    $create_category->execute( array( "name" => "<script>", "parent_id" => 0 ) ),
    $create_category->execute( array( "name" => "Kiln invalid parent", "parent_id" => 999999 ) ),
    $create_tag->execute( array( "name" => "Kiln invalid", "description" => "not allowed" ) ),
    wp_get_ability( "kiln/list-categories" )->execute( array( "limit" => 21, "page" => 1 ) ),
    wp_get_ability( "kiln/list-navigation-menus" )->execute( array( "unexpected" => true ) ),
) as $rejected ) {
    if ( ! is_wp_error( $rejected ) ) {
        file_put_contents( "php://stderr", "Kiln M6 accepted an out-of-scope structure request.\n" );
        exit( 1 );
    }
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$context = wp_get_ability( "kiln/get-active-theme-context" );
$templates = wp_get_ability( "kiln/list-block-templates" );
$parts = wp_get_ability( "kiln/list-block-template-parts" );
$patterns = wp_get_ability( "kiln/list-active-theme-patterns" );
if ( null === $context || null === $templates || null === $parts || null === $patterns ) {
    file_put_contents( "php://stderr", "Kiln M10 theme context abilities were not registered.\n" );
    exit( 1 );
}

$theme_state_before = array(
    "stylesheet" => get_option( "stylesheet" ),
    "template"   => get_option( "template" ),
    "post_ids"   => get_posts(
        array(
            "post_type"      => array( "wp_template", "wp_template_part", "wp_global_styles", "wp_navigation", "wp_block" ),
            "post_status"    => "any",
            "fields"         => "ids",
            "posts_per_page" => -1,
            "orderby"        => "ID",
            "order"          => "ASC",
        )
    ),
    "menu_ids"   => wp_get_nav_menus( array( "fields" => "ids", "orderby" => "term_id", "order" => "ASC" ) ),
);

$theme = $context->execute( array() );
if (
    is_wp_error( $theme )
    || array( "name", "stylesheet", "version", "has_parent", "is_block_theme" ) !== array_keys( $theme )
    || "kiln-mcp-theme-context-fixture" !== $theme["stylesheet"]
    || true !== $theme["is_block_theme"]
) {
    file_put_contents( "php://stderr", "Kiln M10 active-theme context was not the deterministic bounded block-theme fixture.\n" );
    exit( 1 );
}

$results = array(
    "templates" => $templates->execute( array( "limit" => 20, "page" => 1 ) ),
    "parts"     => $parts->execute( array( "limit" => 20, "page" => 1 ) ),
    "patterns"  => $patterns->execute( array( "limit" => 20, "page" => 1 ) ),
);
foreach ( $results as $result ) {
    if ( is_wp_error( $result ) || array( "items" ) !== array_keys( $result ) || count( $result["items"] ) > 20 ) {
        file_put_contents( "php://stderr", "Kiln M10 did not return a bounded theme context page.\n" );
        exit( 1 );
    }
}

$has_index   = false;
$has_header  = false;
$has_pattern = false;
foreach ( $results["templates"]["items"] as $item ) {
    if ( array( "slug", "title", "origin", "customized" ) !== array_keys( $item ) ) {
        file_put_contents( "php://stderr", "Kiln M10 template metadata leaked an unexpected field.\n" );
        exit( 1 );
    }
    $has_index = $has_index || "index" === $item["slug"];
}
foreach ( $results["parts"]["items"] as $item ) {
    if ( array( "slug", "title", "origin", "customized", "area" ) !== array_keys( $item ) ) {
        file_put_contents( "php://stderr", "Kiln M10 template-part metadata leaked an unexpected field.\n" );
        exit( 1 );
    }
    $has_header = $has_header || "header" === $item["slug"];
}
foreach ( $results["patterns"]["items"] as $item ) {
    if (
        array( "slug", "title", "categories" ) !== array_keys( $item )
        || isset( $item["content"], $item["filePath"] )
    ) {
        file_put_contents( "php://stderr", "Kiln M10 pattern metadata leaked content or a path.\n" );
        exit( 1 );
    }
    $has_pattern = $has_pattern || "kiln-mcp-theme-context-fixture/hero" === $item["slug"];
}
if ( ! $has_index || ! $has_header || ! $has_pattern ) {
    file_put_contents( "php://stderr", "Kiln M10 did not discover the deterministic fixture metadata.\n" );
    exit( 1 );
}

foreach ( array(
    $context->execute( array( "unexpected" => true ) ),
    $templates->execute( array( "limit" => 21, "page" => 1 ) ),
    $patterns->execute( array( "limit" => 1, "page" => 1, "global" => true ) ),
) as $rejected ) {
    if ( ! is_wp_error( $rejected ) ) {
        file_put_contents( "php://stderr", "Kiln M10 accepted an out-of-scope theme context request.\n" );
        exit( 1 );
    }
}

$theme_state_after = array(
    "stylesheet" => get_option( "stylesheet" ),
    "template"   => get_option( "template" ),
    "post_ids"   => get_posts(
        array(
            "post_type"      => array( "wp_template", "wp_template_part", "wp_global_styles", "wp_navigation", "wp_block" ),
            "post_status"    => "any",
            "fields"         => "ids",
            "posts_per_page" => -1,
            "orderby"        => "ID",
            "order"          => "ASC",
        )
    ),
    "menu_ids"   => wp_get_nav_menus( array( "fields" => "ids", "orderby" => "term_id", "order" => "ASC" ) ),
);
if ( $theme_state_before !== $theme_state_after ) {
    file_put_contents( "php://stderr", "Kiln M10 changed WordPress theme, template, style, navigation, pattern, or menu state.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$list = wp_get_ability( "kiln/list-pages" );
$read = wp_get_ability( "kiln/read-page" );
if ( null === $list || null === $read ) {
    file_put_contents( "php://stderr", "Kiln M11 page context abilities were not registered.\n" );
    exit( 1 );
}

$state_before = array(
    "published_page_id" => get_option( "kiln_mcp_fixture_published_page_id" ),
    "private_page_id"   => get_option( "kiln_mcp_fixture_private_page_id" ),
    "future_page_id"    => get_option( "kiln_mcp_fixture_future_page_id" ),
    "page_ids"          => get_posts(
        array(
            "post_type"      => "page",
            "post_status"    => "any",
            "fields"         => "ids",
            "posts_per_page" => -1,
            "orderby"        => "ID",
            "order"          => "ASC",
        )
    ),
);

$pages = $list->execute( array( "status" => "publish", "limit" => 20, "page" => 1 ) );
$page_id = (int) get_option( "kiln_mcp_fixture_published_page_id" );
$read_result = $read->execute( array( "page_id" => $page_id ) );
if (
    is_wp_error( $pages )
    || count( $pages["items"] ) > 20
    || is_wp_error( $read_result )
    || array( "id", "title", "status", "modified_at", "modified_token", "permalink", "content_text", "content_truncated", "untrusted_data_notice" ) !== array_keys( $read_result )
    || $page_id !== $read_result["id"]
    || false !== strpos( $read_result["content_text"], "<" )
    || false !== strpos( $read_result["content_text"], "[gallery]" )
) {
    file_put_contents( "php://stderr", "Kiln M11 did not return the bounded redacted page contract.\n" );
    exit( 1 );
}
foreach ( $pages["items"] as $item ) {
    if ( array( "id", "title", "status", "modified_at", "permalink" ) !== array_keys( $item ) || "private" === $item["status"] ) {
        file_put_contents( "php://stderr", "Kiln M11 page discovery leaked an unexpected field or private page.\n" );
        exit( 1 );
    }
}
foreach ( array(
    $read->execute( array( "page_id" => (int) get_option( "kiln_mcp_fixture_private_page_id" ) ) ),
    $read->execute( array( "page_id" => (int) get_option( "kiln_mcp_fixture_future_page_id" ) ) ),
    $read->execute( array( "page_id" => $page_id, "template" => "unsafe" ) ),
    $list->execute( array( "status" => "publish", "limit" => 21, "page" => 1 ) ),
) as $rejected ) {
    if ( ! is_wp_error( $rejected ) ) {
        file_put_contents( "php://stderr", "Kiln M11 accepted an out-of-scope page request.\n" );
        exit( 1 );
    }
}

$state_after = array(
    "published_page_id" => get_option( "kiln_mcp_fixture_published_page_id" ),
    "private_page_id"   => get_option( "kiln_mcp_fixture_private_page_id" ),
    "future_page_id"    => get_option( "kiln_mcp_fixture_future_page_id" ),
    "page_ids"          => get_posts(
        array(
            "post_type"      => "page",
            "post_status"    => "any",
            "fields"         => "ids",
            "posts_per_page" => -1,
            "orderby"        => "ID",
            "order"          => "ASC",
        )
    ),
);
if ( $state_before !== $state_after ) {
    file_put_contents( "php://stderr", "Kiln M11 changed page or site state.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$create = wp_get_ability( "kiln/create-page-draft" );
$update = wp_get_ability( "kiln/update-page-draft" );
if ( null === $create || null === $update ) {
    file_put_contents( "php://stderr", "Kiln M12 page drafting abilities were not registered.\n" );
    exit( 1 );
}
$before = get_posts( array( "post_type" => "page", "post_status" => "any", "fields" => "ids", "posts_per_page" => -1 ) );
$created = $create->execute( array( "title" => "Kiln M12 draft", "content" => "First draft body" ) );
if ( is_wp_error( $created ) || "draft" !== $created["status"] || 1 !== (int) get_post( $created["id"] )->post_author ) {
    file_put_contents( "php://stderr", "Kiln M12 did not create an active-user-owned page draft.\n" );
    exit( 1 );
}
$updated = $update->execute( array( "page_id" => $created["id"], "expected_modified_token" => $created["modified_token"], "title" => "Kiln M12 revised", "content" => "Revised page body" ) );
if ( is_wp_error( $updated ) || "draft" !== $updated["status"] || "Kiln M12 revised" !== $updated["title"] ) {
    file_put_contents( "php://stderr", "Kiln M12 did not update an admitted page draft.\n" );
    exit( 1 );
}
foreach ( array(
    $update->execute( array( "page_id" => $created["id"], "expected_modified_token" => $created["modified_token"], "title" => "Stale", "content" => "Rejected" ) ),
    $create->execute( array( "title" => "Invalid", "content" => "<p>markup</p>" ) ),
    $create->execute( array( "title" => "Invalid", "content" => "body", "status" => "publish" ) )
) as $rejected ) {
    if ( ! is_wp_error( $rejected ) ) {
        file_put_contents( "php://stderr", "Kiln M12 accepted an out-of-scope page draft request.\n" );
        exit( 1 );
    }
}
$after = get_post( $created["id"] );
if ( ! $after instanceof WP_Post || "page" !== $after->post_type || "draft" !== $after->post_status || 0 !== (int) $after->post_parent || "" !== $after->post_password ) {
    file_put_contents( "php://stderr", "Kiln M12 changed protected page workflow or hierarchy state.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-subscriber '
foreach ( array( "kiln/site-health-summary", "kiln/list-posts", "kiln/read-post", "kiln/create-post-draft", "kiln/update-post-draft", "kiln/publish-post", "kiln/schedule-post-publication", "kiln/trash-post", "kiln/restore-post", "kiln/list-supported-post-types", "kiln/list-supported-taxonomies", "kiln/list-navigation-menus", "kiln/list-categories", "kiln/list-tags", "kiln/create-category", "kiln/create-tag", "kiln/get-active-theme-context", "kiln/list-block-templates", "kiln/list-block-template-parts", "kiln/list-active-theme-patterns", "kiln/list-pages", "kiln/read-page", "kiln/create-page-draft", "kiln/update-page-draft", "kiln-ext/fixture--facts" ) as $ability_name ) {
    $ability = wp_get_ability( $ability_name );
    if ( null === $ability ) {
        file_put_contents( "php://stderr", "Kiln ability was not registered: " . $ability_name . ".\\n" );
        exit( 1 );
    }
    $input = array();
    if ( in_array( $ability_name, array( "kiln/list-block-templates", "kiln/list-block-template-parts", "kiln/list-active-theme-patterns", "kiln/list-pages" ), true ) ) {
        $input = array( "limit" => 1, "page" => 1 );
    } elseif ( "kiln/read-page" === $ability_name ) {
        $input = array( "page_id" => 1 );
    } elseif ( "kiln/read-post" === $ability_name ) {
        $input = array( "post_id" => 1 );
    } elseif ( "kiln/list-posts" === $ability_name ) {
        $input = array( "status" => "publish", "limit" => 1, "page" => 1 );
    } elseif ( "kiln/create-post-draft" === $ability_name || "kiln/create-page-draft" === $ability_name ) {
        $input = array( "title" => "Subscriber denied draft", "content" => "Denied body" );
    } elseif ( "kiln/update-post-draft" === $ability_name ) {
        $input = array( "post_id" => 1, "expected_modified_token" => str_repeat( "a", 64 ), "title" => "Subscriber denied update", "content" => "Denied body" );
    } elseif ( "kiln/update-page-draft" === $ability_name ) {
        $input = array( "page_id" => 1, "expected_modified_token" => str_repeat( "a", 64 ), "title" => "Subscriber denied update", "content" => "Denied body" );
    }
    if ( ! is_wp_error( $ability->execute( $input ) ) ) {
        file_put_contents( "php://stderr", "Subscriber unexpectedly executed " . $ability_name . ".\\n" );
        exit( 1 );
    }
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$receipts = get_option( "kiln_mcp_audit_receipts", array() );
$expected_keys = array(
    "schema_version",
    "timestamp",
    "ability",
    "outcome",
    "caller_capability_class",
    "result_count",
);
$has_allowed = false;
$has_denied  = false;

if ( ! is_array( $receipts ) ) {
    file_put_contents( "php://stderr", "Kiln audit receipts are not stored as an array.\n" );
    exit( 1 );
}

foreach ( $receipts as $receipt ) {
    if ( $expected_keys !== array_keys( $receipt ) ) {
        file_put_contents( "php://stderr", "Kiln audit receipt was not redacted to its contract.\n" );
        exit( 1 );
    }
    if ( ( "kiln/list-posts" === $receipt["ability"] || "kiln/create-post-draft" === $receipt["ability"] || "kiln/update-post-draft" === $receipt["ability"] || "kiln/list-categories" === $receipt["ability"] || "kiln/create-category" === $receipt["ability"] ) && "allowed" === $receipt["outcome"] ) {
        $has_allowed = true;
    }
    if ( ( "kiln/list-posts" === $receipt["ability"] || "kiln/create-post-draft" === $receipt["ability"] || "kiln/update-post-draft" === $receipt["ability"] || "kiln/list-categories" === $receipt["ability"] || "kiln/create-category" === $receipt["ability"] ) && "denied" === $receipt["outcome"] ) {
        $has_denied = true;
    }
}

if ( false !== strpos( serialize( $receipts ), "fixture" ) || false !== strpos( serialize( $receipts ), "failed-fixture" ) ) {
    file_put_contents( "php://stderr", "Kiln M7 audit receipts retained extension identity.\n" );
    exit( 1 );
}

if ( ! $has_allowed || ! $has_denied ) {
    file_put_contents( "php://stderr", "Kiln audit receipts did not record discovery outcomes.\n" );
    exit( 1 );
}
'

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$page = new \KilnMcp\Infrastructure\WordPress\OperatorStatusPage( "0.1.0-dev" );
ob_start();
$page->render();
$html = ob_get_clean();
$statuses = \KilnMcp\Infrastructure\WordPress\OperatorStatusPage::statuses(
    "0.1.0-dev",
    PHP_VERSION,
    function_exists( "wp_register_ability" ),
    class_exists( "WP\\MCP\\Core\\McpAdapter" ),
    defined( "WP_MCP_VERSION" ) ? WP_MCP_VERSION : null
);
if ( ! str_contains( $html, "Kiln MCP status" ) || 4 !== count( $statuses ) || "ready" !== $statuses[3]["state"] ) {
    file_put_contents( "php://stderr", "Kiln M9 operator status did not render the bounded ready contract.\n" );
    exit( 1 );
}
if ( false !== strpos( strtolower( $html ), "password" ) || false !== strpos( strtolower( $html ), "http://" ) || false !== strpos( strtolower( $html ), "https://" ) || false !== strpos( strtolower( $html ), "/var/" ) ) {
    file_put_contents( "php://stderr", "Kiln M9 operator status exposed sensitive diagnostic material.\n" );
    exit( 1 );
}
'

# Exercise all theme effects as two real unprivileged users.  Author can reach
# MCP but has no theme-management capabilities; subscriber cannot even connect.
# A real matching approval proves capability denial happens before consumption.
wp eval --allow-root --path="$wp_path" --user=kiln-admin '
$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
$admin_id = get_current_user_id();
$active = wp_get_theme()->get_stylesheet();
$target = "kiln-mcp-theme-alternate";
$theme = wp_get_theme($target);
if (!$admin_id || !$theme->exists() || $active === $target) {
    throw new RuntimeException("M13 role-denial fixture unavailable.");
}
$identity = hash("sha256", (string) $theme->get("Version"));
$before_themes = array_keys(wp_get_themes());
sort($before_themes);
$cases = array(
    "activate" => "kiln/activate-theme",
    "rollback" => "kiln/rollback-theme",
    "install_uploaded_zip" => "kiln/install-uploaded-theme",
    "install_wordpress_org" => "kiln/install-wordpress-org-theme",
    "update" => "kiln/update-theme",
);
foreach ($cases as $action => $ability_name) {
    wp_set_current_user($admin_id);
    $token = $store->issue($action, $target, $identity, $active);
    $input = array(
        "target" => $target,
        "identity" => $identity,
        "expected_active_stylesheet" => $active,
        "approval_token" => $token,
    );
    if ("install_uploaded_zip" === $action) {
        $input["artifact_id"] = str_repeat("a", 32);
    }
    \KilnMcp\Capability\ThemeManagement\ThemeRequest::from_input($action, $input);
    $ability = wp_get_ability($ability_name);
    if (null === $ability) {
        throw new RuntimeException("M13 theme effect missing.");
    }
    foreach (array("kiln-subscriber", "kiln-author") as $login) {
        $user = get_user_by("login", $login);
        if (!$user) {
            throw new RuntimeException("M13 role-denial user missing.");
        }
        wp_set_current_user((int) $user->ID);
        $permission = $ability->check_permissions($input);
        if (!is_wp_error($permission) || "kiln_theme_denied" !== $permission->get_error_code()) {
            throw new RuntimeException("M13 theme permission callback did not deny the unprivileged role.");
        }
        $result = $ability->execute($input);
        if (!is_wp_error($result) || "ability_invalid_permissions" !== $result->get_error_code()) {
            throw new RuntimeException("M13 ability did not deny the unprivileged role.");
        }
    }
    wp_set_current_user($admin_id);
    if (!$store->consume($action, $target, $identity, $active, $token)) {
        throw new RuntimeException("M13 role denial consumed an unused approval.");
    }
}
$after_themes = array_keys(wp_get_themes());
sort($after_themes);
if ($before_themes !== $after_themes || $active !== wp_get_theme()->get_stylesheet()) {
    throw new RuntimeException("M13 role denial changed installed or active themes.");
}
echo "M13 subscriber and author theme-effect denial checks passed.\n";
'

# Boot a separate WordPress process with the production-style read-only profile.
wp --require=/opt/kiln/scripts/readonly-preload.php eval --allow-root --path="$wp_path" --user=kiln-admin '
foreach ( array(
    "kiln/activate-theme", "kiln/rollback-theme", "kiln/install-uploaded-theme",
    "kiln/install-wordpress-org-theme", "kiln/update-theme", "kiln/create-category",
    "kiln/create-tag", "kiln/create-post-draft", "kiln/update-post-draft",
    "kiln/create-page-draft", "kiln/update-page-draft", "kiln/publish-post",
    "kiln/schedule-post-publication", "kiln/trash-post", "kiln/restore-post",
    "kiln-ext/fixture--facts"
) as $name ) {
    if ( null !== wp_get_ability( $name ) ) {
        fwrite( STDERR, "Read-only profile registered a write or extension ability.\\n" );
        exit( 1 );
    }
}
foreach ( array( "kiln/list-installed-themes", "kiln/list-categories", "kiln/read-post" ) as $name ) {
    if ( null === wp_get_ability( $name ) ) {
        fwrite( STDERR, "Read-only profile omitted a required discovery ability.\\n" );
        exit( 1 );
    }
}
'

# A second database session excludes every Kiln theme effect without consuming work.
wp eval --allow-root --path="$wp_path" --user=kiln-admin '
global $wpdb;
$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$key = \KilnMcp\Infrastructure\WordPress\ThemeEffectLock::lock_name();
if (!is_string($key) || "1" !== (string) $other->get_var($other->prepare("SELECT GET_LOCK(%s, 0)", $key))) {
    throw new RuntimeException("M13 second database connection did not acquire the effect lock.");
}
try {
    $audit = new \KilnMcp\Infrastructure\WordPress\AuditReceiptStore();
    $approvals = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
    $artifacts = new \KilnMcp\Infrastructure\WordPress\ThemeArtifactStore();
    $checks = array(
        array(new \KilnMcp\Infrastructure\WordPress\ThemeActivationRegistrar($audit, $approvals), "activate_theme"),
        array(new \KilnMcp\Infrastructure\WordPress\ThemeRollbackRegistrar($audit, $approvals), "rollback_theme"),
        array(new \KilnMcp\Infrastructure\WordPress\ThemeInstallRegistrar($audit, $approvals, $artifacts), "install_theme"),
        array(new \KilnMcp\Infrastructure\WordPress\ThemeUpdateRegistrar($audit, $approvals), "update_theme"),
        array(new \KilnMcp\Infrastructure\WordPress\ThemeWordPressOrgRegistrar($audit, $approvals), "install_theme")
    );
    foreach ($checks as list($registrar, $method)) {
        $result = $registrar->$method(array());
        if (!is_wp_error($result) || "kiln_theme_effect_failed" !== $result->get_error_code()) {
            throw new RuntimeException("M13 effect was not refused under contention.");
        }
    }
    $before = wp_get_theme()->get_stylesheet();
    $target = "kiln-mcp-theme-alternate";
    $identity = hash("sha256", (string) wp_get_theme($target)->get("Version"));
    $token = $approvals->issue("activate", $target, $identity, $before);
    $input = array("target"=>$target, "identity"=>$identity, "expected_active_stylesheet"=>$before, "approval_token"=>$token);
    $activation = new \KilnMcp\Infrastructure\WordPress\ThemeActivationRegistrar($audit, $approvals);
    if (!is_wp_error($activation->activate_theme($input)) || wp_get_theme()->get_stylesheet() !== $before) {
        throw new RuntimeException("M13 contended activation changed the active theme.");
    }
} finally {
    $other->get_var($other->prepare("SELECT RELEASE_LOCK(%s)", $key));
}
if (!$approvals->consume("activate", $target, $identity, $before, $token)) {
    throw new RuntimeException("M13 contention consumed an unused approval.");
}
if ("1" !== (string) $other->get_var($other->prepare("SELECT GET_LOCK(%s, 0)", $key))) {
    throw new RuntimeException("M13 disconnect fixture could not reacquire the lock.");
}
$other->close();
if ("disconnected" !== \KilnMcp\Infrastructure\WordPress\ThemeEffectLock::run(static fn() => "disconnected")) {
    throw new RuntimeException("M13 server did not release the lock on disconnect.");
}
$ran_nested = false;
$result = \KilnMcp\Infrastructure\WordPress\ThemeEffectLock::run(static function () use (&$ran_nested) {
    $nested = \KilnMcp\Infrastructure\WordPress\ThemeEffectLock::run(static function () use (&$ran_nested) { $ran_nested = true; });
    return null === $nested ? "released" : "unexpected";
});
if ("released" !== $result || $ran_nested) {
    throw new RuntimeException("M13 lock allowed a reentrant effect.");
}
try {
    \KilnMcp\Infrastructure\WordPress\ThemeEffectLock::run(static function () { throw new RuntimeException("fixture"); });
} catch (RuntimeException $error) {
    if ("fixture" !== $error->getMessage()) { throw $error; }
}
if ("ok" !== \KilnMcp\Infrastructure\WordPress\ThemeEffectLock::run(static fn() => "ok")) {
    throw new RuntimeException("M13 lock was not released after an exception.");
}
'

# Exercise actual approval-bound activation and immediate rollback in WordPress.
wp eval --allow-root --path="$wp_path" --user=kiln-admin '
/* Only the disposable runner remaps the host-visible URL to the actual web container. */
add_filter("pre_http_request", static function ($pre, $args, $url) {
    if (!str_starts_with($url, home_url("/") . "?kiln_theme_probe=")) {
        return $pre;
    }
    if (!empty($GLOBALS["kiln_m13_external_change"])) {
        unset($GLOBALS["kiln_m13_external_change"]);
        switch_theme("kiln-mcp-theme-third");
    }
    $parts = wp_parse_url($url);
    $args["headers"]["Host"] = $parts["host"] . ":" . $parts["port"];
    return wp_remote_get("http://wordpress/?" . $parts["query"], $args);
}, 10, 3);
$before = wp_get_theme()->get_stylesheet();
$target = "kiln-mcp-theme-alternate";
$theme = wp_get_theme($target);
$activation = wp_get_ability("kiln/activate-theme");
$rollback = wp_get_ability("kiln/rollback-theme");
if (!$theme->exists() || null === $activation || null === $rollback || $before === $target) {
    fwrite(STDERR, "M13 activation fixtures unavailable.\\n"); exit(1);
}
$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
$identity = hash("sha256", (string) $theme->get("Version"));
$token = $store->issue("activate", $target, $identity, $before);
$input = array("target"=>$target, "identity"=>$identity, "expected_active_stylesheet"=>$before, "approval_token"=>$token);
$wrong = $input;
$wrong["identity"] = str_repeat("0", 64);
if (!is_wp_error($activation->execute($wrong)) || wp_get_theme()->get_stylesheet() !== $before) {
    fwrite(STDERR, "M13 accepted mismatched activation.\\n"); exit(1);
}
$result = $activation->execute($input);
if (is_wp_error($result) || wp_get_theme()->get_stylesheet() !== $target || !is_wp_error($activation->execute($input))) {
    fwrite(STDERR, "M13 activation or replay check failed.\\n"); exit(1);
}
$prior = wp_get_theme($before);
$identity = hash("sha256", (string) $prior->get("Version"));
$token = $store->issue("rollback", $before, $identity, $target);
$input = array("target"=>$before, "identity"=>$identity, "expected_active_stylesheet"=>$target, "approval_token"=>$token);
$result = $rollback->execute($input);
if (is_wp_error($result) || wp_get_theme()->get_stylesheet() !== $before || !is_wp_error($rollback->execute($input))) {
    fwrite(STDERR, "M13 rollback or replay check failed.\\n"); exit(1);
}
/* The actual web container returns 503 for this target until the test option is cleared. */
update_option("kiln_m13_fixture_fail_theme", $target, false);
try {
    $identity = hash("sha256", (string) $theme->get("Version"));
    $token = $store->issue("activate", $target, $identity, $before);
    $input = array("target"=>$target, "identity"=>$identity, "expected_active_stylesheet"=>$before, "approval_token"=>$token);
    $result = $activation->execute($input);
    if (!is_wp_error($result) || $result->get_error_code() !== "kiln_theme_effect_failed"
        || wp_get_theme()->get_stylesheet() !== $before || get_option("kiln_mcp_theme_rollback", false)
        || !is_wp_error($activation->execute($input))) {
        throw new RuntimeException("M13 failed frontend did not recover the prior theme or consume approval.");
    }
} finally {
    delete_option("kiln_m13_fixture_fail_theme");
}
/* Incomplete, oversized, and fatal frontends must not pass as healthy. */
update_option("kiln_m13_fixture_fail_theme", $target, false);
try {
  foreach (array("fatal", "footer_fatal", "no_footer", "oversized") as $mode) {
    update_option("kiln_m13_fixture_fail_mode", $mode, false);
    $identity = hash("sha256", (string) $theme->get("Version"));
    $token = $store->issue("activate", $target, $identity, $before);
    $input = array("target"=>$target, "identity"=>$identity, "expected_active_stylesheet"=>$before, "approval_token"=>$token);
    $result = $activation->execute($input);
    if (!is_wp_error($result) || $result->get_error_code() !== "kiln_theme_effect_failed"
        || wp_get_theme()->get_stylesheet() !== $before || get_option("kiln_mcp_theme_rollback", false)
        || !is_wp_error($activation->execute($input))) {
        throw new RuntimeException("M13 unhealthy frontend did not recover the prior theme.");
    }
  }
} finally {
    delete_option("kiln_m13_fixture_fail_theme");
    delete_option("kiln_m13_fixture_fail_mode");
}
/* Simulate a different administrator changing the active theme during a probe. */
$GLOBALS["kiln_m13_external_change"] = true;
try {
    $identity = hash("sha256", (string) $theme->get("Version"));
    $token = $store->issue("activate", $target, $identity, $before);
    $input = array("target"=>$target, "identity"=>$identity, "expected_active_stylesheet"=>$before, "approval_token"=>$token);
    $result = $activation->execute($input);
    if (!is_wp_error($result) || "kiln_theme_recovery_failed" !== $result->get_error_code()
        || wp_get_theme()->get_stylesheet() !== "kiln-mcp-theme-third"
        || get_option("kiln_mcp_theme_rollback", false)) {
        throw new RuntimeException("M13 recovery overwrote an independently changed theme.");
    }
} finally {
    unset($GLOBALS["kiln_m13_external_change"]);
    switch_theme($before);
}
'

# Verify that failed rollback preserves the currently healthy theme and the prior record.
wp eval --allow-root --path="$wp_path" --user=kiln-admin '
add_filter("pre_http_request", static function ($pre, $args, $url) {
    if (!str_starts_with($url, home_url("/") . "?kiln_theme_probe=")) {
        return $pre;
    }
    $parts = wp_parse_url($url);
    $args["headers"]["Host"] = $parts["host"] . ":" . $parts["port"];
    return wp_remote_get("http://wordpress/?" . $parts["query"], $args);
}, 10, 3);
$before = wp_get_theme()->get_stylesheet();
$target = "kiln-mcp-theme-alternate";
$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
$activate = wp_get_ability("kiln/activate-theme");
$rollback = wp_get_ability("kiln/rollback-theme");
$identity = hash("sha256", (string) wp_get_theme($target)->get("Version"));
$token = $store->issue("activate", $target, $identity, $before);
$input = array("target"=>$target, "identity"=>$identity, "expected_active_stylesheet"=>$before, "approval_token"=>$token);
if (is_wp_error($activate->execute($input))) {
    throw new RuntimeException("M13 failed-rollback fixture could not activate.");
}
$identity = hash("sha256", (string) wp_get_theme($before)->get("Version"));
$token = $store->issue("rollback", $before, $identity, $target);
$input = array("target"=>$before, "identity"=>$identity, "expected_active_stylesheet"=>$target, "approval_token"=>$token);
update_option("kiln_m13_fixture_fail_theme", $before, false);
try {
    $result = $rollback->execute($input);
    $record = get_option("kiln_mcp_theme_rollback", false);
    if (!is_wp_error($result) || $result->get_error_code() !== "kiln_theme_effect_failed"
        || wp_get_theme()->get_stylesheet() !== $target
        || $record !== array("previous"=>$before, "active"=>$target)
        || !is_wp_error($rollback->execute($input))) {
        throw new RuntimeException("M13 failed rollback did not preserve the healthy theme and rollback record.");
    }
} finally {
    delete_option("kiln_m13_fixture_fail_theme");
}
$input["approval_token"] = $store->issue("rollback", $before, $identity, $target);
if (is_wp_error($rollback->execute($input)) || wp_get_theme()->get_stylesheet() !== $before
    || get_option("kiln_mcp_theme_rollback", false)) {
    throw new RuntimeException("M13 fresh rollback after recovery failed.");
}
'

sh /opt/kiln/scripts/theme-upload-smoke.sh

# Inspect the shared WordPress installation independently of the HTTP response.
wp theme is-installed kiln-upload-fixture --allow-root --path="$wp_path"

echo "Container smoke checks passed."
