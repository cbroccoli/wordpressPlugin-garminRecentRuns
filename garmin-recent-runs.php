<?php
/**
 * Plugin Name: Garmin Recent Runs
 * Description: Displays your last 5 runs from the Garmin Connect Personal API via the [garmin_runs] shortcode.
 * Version: 1.2
 * Author: Chris Broccoli (with Google AI's help)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// 1. Add a settings page under Settings > Garmin Runs
add_action( 'admin_menu', function() {
    add_options_page( 'Garmin Runs Settings', 'Garmin Runs', 'manage_options', 'garmin-runs', 'grr_settings_page' );
});

add_action( 'admin_init', function() {
    register_setting( 'grr_settings_group', 'grr_personal_api_key', 'sanitize_text_field' );
});

function grr_settings_page() {
    // Handle manual cache clear if requested
    if ( isset( $_POST['grr_clear_cache'] ) && check_admin_referer( 'grr_clear_cache_action' ) ) {
        delete_transient( 'grr_garmin_bearer_token' );
        delete_transient( 'grr_last_five_runs' );
        echo '<div class="notice notice-success is-dismissible"><p>Garmin cache cleared.</p></div>';
    }
    ?>
    <div class="wrap">
        <h1>Garmin Personal API Settings</h1>
        <form method="post" action="options.php">
            <?php settings_fields( 'grr_settings_group' ); ?>
            <table class="form-table">
                <tr>
                    <th scope="row">Personal API Key</th>
                    <td>
                        <input type="password" name="grr_personal_api_key" value="<?php echo esc_attr( get_option( 'grr_personal_api_key' ) ); ?>" class="regular-text" />
                        <p class="description">Paste your Garmin Connect Personal API key (starts with <code>GCDC_</code>).</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>

        <hr />
        <h2>Cache Management</h2>
        <form method="post">
            <?php wp_nonce_field( 'grr_clear_cache_action' ); ?>
            <p>Runs are cached for 30 minutes and access tokens for 20 hours. Clear the cache to force a fresh fetch immediately.</p>
            <input type="submit" name="grr_clear_cache" class="button button-secondary" value="Clear Garmin Cache" />
        </form>
    </div>
    <?php
}

// 2. Exchange the Personal API Key for a 24-hour Bearer Token (cached for 20 hours)
function grr_get_access_token() {
    $cached_token = get_transient( 'grr_garmin_bearer_token' );
    if ( $cached_token ) {
        return $cached_token;
    }

    $api_key = trim( get_option( 'grr_personal_api_key' ) );
    if ( empty( $api_key ) ) {
        return new WP_Error( 'missing_key', 'Garmin Personal API key is not configured.' );
    }

    $response = wp_remote_post( 'https://personal.connectapi.garmin.com/personalapitoken-service/personal-api/personal-api-key/token', [
        'headers' => [
            'Authorization' => 'ApiKey ' . $api_key,
        ],
        'timeout' => 15,
    ]);

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $code = wp_remote_retrieve_response_code( $response );
    $body = trim( wp_remote_retrieve_body( $response ) );

    if ( $code !== 200 || empty( $body ) ) {
        return new WP_Error(
            'token_error',
            sprintf( 'Failed to retrieve Garmin access token (HTTP %d). Verify your API key is active and not expired.', $code )
        );
    }

    // Tokens last 24 hours; cache for 20 hours to refresh safely before expiry
    set_transient( 'grr_garmin_bearer_token', $body, 20 * HOUR_IN_SECONDS );
    return $body;
}

// 3. Fetch the last 5 runs (cached for 30 minutes)
function grr_fetch_last_five_runs() {
    $cached_runs = get_transient( 'grr_last_five_runs' );
    if ( false !== $cached_runs ) {
        return $cached_runs;
    }

    $token = grr_get_access_token();
    if ( is_wp_error( $token ) ) {
        return $token;
    }

    $url = add_query_arg( [
        'start'        => 0,
        'limit'        => 5,
        'activityType' => 'running',
    ], 'https://personal.connectapi.garmin.com/activitylist-service/activities/search/activities' );

    $response = wp_remote_get( $url, [
        'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Accept'        => 'application/json',
        ],
        'timeout' => 15,
    ]);

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $code     = wp_remote_retrieve_response_code( $response );
    $raw_body = wp_remote_retrieve_body( $response );

    if ( $code !== 200 ) {
        return new WP_Error(
            'api_http_error',
            sprintf( 'Garmin Activity API returned HTTP %d: %s', $code, wp_strip_all_tags( substr( $raw_body, 0, 200 ) ) )
        );
    }

    $activities = json_decode( $raw_body, true );
    if ( ! is_array( $activities ) ) {
        return new WP_Error( 'parse_error', 'Invalid JSON response from Garmin Activity API.' );
    }

    set_transient( 'grr_last_five_runs', $activities, 30 * MINUTE_IN_SECONDS );
    return $activities;
}

// Helper: Convert speed (meters/second) to formatted pace (mm:ss /km)
function grr_format_pace( $speed_mps ) {
    if ( empty( $speed_mps ) || $speed_mps <= 0 ) {
        return 'N/A';
    }
    $seconds_per_km = 1000 / $speed_mps;
    $minutes        = floor( $seconds_per_km / 60 );
    $seconds        = round( fmod( $seconds_per_km, 60 ) );

    // Handle edge case where seconds round up to 60 (e.g., 4:60 -> 5:00)
    if ( $seconds === 60.0 ) {
        $minutes++;
        $seconds = 0;
    }

    return sprintf( '%d:%02d /km', $minutes, $seconds );
}

// 4. Register the [garmin_runs] shortcode
add_shortcode( 'garmin_runs', function() {
    $runs = grr_fetch_last_five_runs();

    if ( is_wp_error( $runs ) ) {
        return '<p><em>Garmin Error: ' . esc_html( $runs->get_error_message() ) . '</em></p>';
    }

    if ( empty( $runs ) ) {
        return '<p>No recent runs found.</p>';
    }

    ob_start();
    echo '<ul class="garmin-recent-runs">';
    foreach ( $runs as $run ) {
        $name        = esc_html( $run['activityName'] ?? 'Run' );
        $date        = esc_html( date_i18n( get_option( 'date_format' ), strtotime( $run['startTimeLocal'] ?? 'now' ) ) );
        $distance_km = number_format( ( $run['distance'] ?? 0 ) / 1000, 2 );
        $duration_m  = round( ( $run['duration'] ?? 0 ) / 60 );
        $pace        = esc_html( grr_format_pace( $run['averageSpeed'] ?? 0 ) );
        $avg_hr      = ! empty( $run['averageHR'] ) ? round( $run['averageHR'] ) . ' bpm' : 'N/A';
        $elevation   = isset( $run['elevationGain'] ) ? round( $run['elevationGain'] ) . ' m' : '0 m';

        printf(
            '<li><strong>%s</strong> (%s)<br>Distance: %s km &bull; Time: %d min &bull; Pace: %s &bull; Avg HR: %s &bull; Elev Gain: +%s</li>',
            $name,
            $date,
            $distance_km,
            $duration_m,
            $pace,
            esc_html( $avg_hr ),
            esc_html( $elevation )
        );
    }
    echo '</ul>';
    return ob_get_clean();
});