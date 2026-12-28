# wordpressPlugin-garminRecentRuns
A Wordpress Plugin that adds my 5 most recent runs from the Garmin personal API.

## Step 1: Generate Your Personal API Key

1. Sign in to Garmin Connect Web in your browser.
2. Navigate to Profile & Account > Settings > Personal API Key.
3. Click Create Key, accept the terms, and select an expiration period (up to one year).
4. Copy the key immediately—Garmin only displays it once.

## Step 2: Create the WordPress Plugin

Create a new folder in wp-content/plugins/ named garmin-recent-runs, and add a file inside it called garmin-recent-runs.php

## Step 3: Activate and Display

1. Go to Plugins in your WordPress admin dashboard and activate Garmin Recent Runs.
2. Go to Settings > Garmin Runs, paste your API key, and click Save Changes.
3. Add the [garmin_runs] shortcode to any post, page, or widget block


## Important Caveats to Keep in Mind

- Token Lifecycle: Personal API keys exchange for a Bearer token valid for 24 hours with no refresh token endpoint. The plugin handles this automatically by caching the token for 20 hours and requesting a new one afterward.
- Key Expiration: Your underlying Personal API key will expire after the duration you selected (30, 90, 180, or 365 days). You will need to generate a new key in Garmin Connect and update the plugin settings when Garmin notifies you.
- Activity Filtering: Because Garmin's search endpoint returns all recent activities chronologically, the code fetches the last 25 items and filters for activities containing running in their typeKey so non-running workouts (like cycling or strength) don't crowd out your 5 runs.
