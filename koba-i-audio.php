<?php
/**
* Plugin Name: KOBA-I Audio
 * Version: 3.7.3 - Version 3.7.3: Ironclad Sync with Safety Sentinel  <-- Put your choice here
 * Description: Tier-1 Audiobook & Video Player with Secure Cloud Studio.
 * Author: Kendall Aaron
 * Text Domain: koba-i-audio
 */

if ( ! defined( 'ABSPATH' ) ) exit;
/*
 * -----------------------------------------------------------------------------
 * AUTO-UPDATER INTEGRATION
 * -----------------------------------------------------------------------------
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/updater.php';

if ( class_exists( 'KobaAudioUpdater' ) ) {
    $updater = new KobaAudioUpdater( __FILE__ );
    // This tells the updater where to look for info.json
    $updater->set_username( 'koba-i' );
    $updater->set_repository( 'https://audio.koba-i.com/updates/info.json' );
    $updater->initialize();
}
// 1. CONSTANTS
define( 'KOBA_IA_PATH', plugin_dir_path( __FILE__ ) );
define( 'KOBA_IA_URL', plugin_dir_url( __FILE__ ) );

// 2. LOAD DEPENDENCIES
if ( file_exists( KOBA_IA_PATH . 'vendor/autoload.php' ) ) {
    require_once KOBA_IA_PATH . 'vendor/autoload.php';
}

$modules = [
    'includes/safety-sentinel.php',
    'includes/ai-engine.php',
    'includes/ai-processor.php',
    'includes/streaming.php',
    'includes/ajax.php',
    'includes/admin.php',
    'includes/security.php',
    'includes/edd-bridge.php',
    'includes/shortcodes.php',
    'includes/updater.php',
];

foreach ($modules as $module) {
    if ( file_exists( KOBA_IA_PATH . $module ) ) require_once KOBA_IA_PATH . $module;
}

// 3. REGISTER POST TYPE
add_action('init', function() {
    register_post_type('koba_publication', [
        'labels'      => ['name' => 'Publications', 'singular_name' => 'Publication', 'add_new_item' => 'Add New Audiobook'],
        'public'      => true, 
        'show_ui'     => true, 
        'show_in_menu' => true,
        'menu_icon'   => 'dashicons-album',
        'supports'    => ['title'],
        'show_in_rest' => true
    ]);
});

/**
 * KOBA-I: THE GHOST GATE INTERCEPTOR
 * Intercepts /{author}/player/{book}/ URLs to serve the secure, full-screen player.
 */
add_action('template_redirect', function() {
    $path = trim($_SERVER['REQUEST_URI'], '/');
    $parts = explode('/', $path);

    // 1. DETECTION: Look for the /player/ keyword in the second URL segment
    if (isset($parts[1]) && $parts[1] === 'player') {
        $book_slug = $parts[2] ?? '';
        
        // Find the book by its slug in the EDD 'download' post type
        $book = get_page_by_path($book_slug, OBJECT, 'download');

        if (!$book) {
            return; // Not a valid book slug, let WordPress handle the 404
        }

        $book_id = $book->ID;
        $user_id = get_current_user_id();

        // 2. SECURITY: Strict verification via Easy Digital Downloads
        $has_access = is_user_logged_in() && edd_has_user_purchased($user_id, $book_id);

        if (!$has_access) {
            // Serve the Security Lock Screen (Defined in bloom-style.css)
            koba_render_minimal_header($book_id);
            echo '
            <div class="koba-lock-screen">
                <div class="koba-lock-text">
                    <h3>🔒 Vault Locked</h3>
                    <p>You must purchase "' . get_the_title($book_id) . '" to access this player.</p>
                    <a href="' . get_permalink($book_id) . '" class="koba-lock-btn">View Purchase Options</a>
                </div>
            </div>';
            exit;
        }

        // 3. SUCCESS: Launch the Full-Screen "App Takeover" UI
        // We bypass the theme entirely to ensure no sidebars or headers overlap
        koba_render_universal_player($book_id);
        exit;
    }
});

/**
 * Helper to render the player environment without theme interference.
 */
function koba_render_universal_player($post_id) {
    // Standardize data for the JS player (bloom-player.js)
    $chapters = get_post_meta($post_id, '_koba_chapters_data', true);
    $cover    = get_post_meta($post_id, '_koba_cover_art_url', true);
    $bg_image = get_post_meta($post_id, '_koba_bg_image_url', true);
    
    // Output a clean HTML shell for the App Takeover
    ?>
    <!DOCTYPE html>
    <html <?php language_attributes(); ?>>
    <head>
        <meta charset="<?php bloginfo( 'charset' ); ?>">
        <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
        <?php wp_head(); // Loads your bloom-style.css and bloom-player.js ?>
    </head>
    <body class="koba-app-environment">
        <div id="koba-bloom-root"></div>
        
        <script>
            // Inject dynamic book data into the player
            window.kobaData = {
                title: "<?php echo esc_js(get_the_title($post_id)); ?>",
                coverUrl: "<?php echo esc_url($cover); ?>",
                bgImage: "<?php echo esc_url($bg_image); ?>",
                logoUrl: "<?php echo esc_url(KOBA_IA_URL . 'assets/koba-logo-text.png'); ?>",
                chapters: <?php echo $chapters ? $chapters : '[]'; ?>
            };
        </script>
        <?php wp_footer(); ?>
    </body>
    </html>
    <?php
}

// 4. STUDIO REDIRECT
add_filter('get_edit_post_link', function($link, $post_id) {
    if (get_post_type($post_id) === 'koba_publication') {
        return admin_url("edit.php?post_type=koba_publication&page=koba-studio&post=$post_id");
    }
    return $link;
}, 10, 2);

add_action('admin_menu', function() {
    add_submenu_page('edit.php?post_type=koba_publication', 'KOBA Studio', 'Studio', 'edit_posts', 'koba-studio', 'koba_render_production_suite');
});

// 5. THE MAIN PLAYER SHORTCODE [koba_player]
add_shortcode('koba_player', function($atts) {
    $post_id = !empty($atts['id']) ? intval($atts['id']) : get_the_ID();
    
    // Fetch Metadata
    $chapters_json = get_post_meta($post_id, '_koba_chapters_data', true);
    // If no chapters, don't render anything
    if (empty($chapters_json)) return '';

    $chapters = json_decode($chapters_json, true) ?: [];
    
    // --- PROCESS CHAPTERS ---
    foreach ($chapters as &$chapter) {
        
        // A. AUTO-LINKER: Generate Transcript URL from Audio URL
        // We do this BEFORE we overwrite the URL with the secure stream link
        $source_url = $chapter['url'] ?? '';
        
        // Only try to guess if no transcript is manually set
        if (empty($chapter['transcript_file_url']) && !empty($source_url)) {
            // Check if it's in the KOBA Vault and the audio-sources folder
            if (strpos($source_url, 'koba-ai-processing-vault') !== false && strpos($source_url, '/audio-sources/') !== false) {
                
                // 1. Swap folder: 'audio-sources' -> 'transcripts'
                $predicted_url = str_replace('/audio-sources/', '/transcripts/', $source_url);
                
                // 2. Append .json (Standard Google STT output is filename.mp3.json)
                $chapter['transcript_file_url'] = $predicted_url . '.json';
            }
        }

        // B. GHOST PROTOCOL: Secure the Audio URL
        $chapter['url'] = get_rest_url(null, "koba-ia/v2/stream/{$chapter['id']}");
    }

    // Enqueue Assets (Ironclad JS)
    // Enqueue Assets
    wp_enqueue_script('koba-bloom-js', KOBA_IA_URL . 'assets/bloom-player.js', [], '3.7.2', true); // <-- UPDATE
    wp_enqueue_style('koba-bloom-css', KOBA_IA_URL . 'assets/bloom-style.css', [], '3.7.2');       // <-- UPDATE

    // Pass Data to Window (Global Scope)
    wp_localize_script('koba-bloom-js', 'kobaData', [
        'title'       => get_the_title($post_id),
        'author'      => get_post_meta($post_id, '_koba_author_name', true) ?: 'Unknown Author',
        'coverUrl'    => get_post_meta($post_id, '_koba_cover_art_url', true),
        'bgImage'     => get_post_meta($post_id, '_koba_bg_image_url', true),
        'logoUrl'     => KOBA_IA_URL . 'assets/koba-logo-text.png',
        'chapters'    => $chapters
    ]);

    return "<div id='koba-bloom-root'></div>";
});

// 6. AUTO-INJECT PLAYER (For Preview Button)
add_filter('the_content', function($content) {
    if (is_singular('koba_publication') && in_the_loop() && is_main_query()) {
        return do_shortcode('[koba_player]') . $content;
    }
    return $content;
});

// 7. MINI PLAYER SHORTCODE [koba_mini]
add_shortcode('koba_mini', function($atts) {
    // 1. Determine Post ID
    if (!empty($atts['id'])) {
        $post_id = intval($atts['id']);
    } else {
        $post_id = get_the_ID();
    }
    
    // 2. Fetch Data
    $chapters_json = get_post_meta($post_id, '_koba_chapters_data', true);
    if (empty($chapters_json)) return '';

    $chapters = json_decode($chapters_json, true) ?: [];
    
    // 3. Process URLs (Same Logic as Main Player)
    foreach ($chapters as &$chapter) {
        // A. Auto-Link Transcript
        $source_url = $chapter['url'] ?? '';
        if (empty($chapter['transcript_file_url']) && !empty($source_url)) {
            if (strpos($source_url, 'koba-ai-processing-vault') !== false && strpos($source_url, '/audio-sources/') !== false) {
                $predicted_url = str_replace('/audio-sources/', '/transcripts/', $source_url);
                $chapter['transcript_file_url'] = $predicted_url . '.json';
            }
        }

        // B. Secure Stream
        $chapter['url'] = get_rest_url(null, "koba-ia/v2/stream/{$chapter['id']}");
    }

    // 4. Enqueue Assets
    // Enqueue Assets   
    wp_enqueue_script('koba-bloom-js', KOBA_IA_URL . 'assets/bloom-player.js', [], '3.7.2', true); // <-- UPDATE
    wp_enqueue_style('koba-bloom-css', KOBA_IA_URL . 'assets/bloom-style.css', [], '3.7.2');       // <-- UPDATE

    // 5. Prepare Payload
    $payload = [
        'mode'        => 'mini',
        'title'       => get_the_title($post_id),
        'author'      => get_post_meta($post_id, '_koba_author_name', true) ?: 'Unknown',
        'coverUrl'    => get_post_meta($post_id, '_koba_cover_art_url', true),
        'chapters'    => $chapters
    ];

    // 6. Render Container
    $json_attr = htmlspecialchars(json_encode($payload), ENT_QUOTES, 'UTF-8');
    return "<div class='koba-mini-root' data-config='$json_attr'></div>";
});