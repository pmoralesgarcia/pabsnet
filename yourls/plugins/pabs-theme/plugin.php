<?php
/*
Plugin Name: Pabs Theme
Plugin URI: https://github.com/pmoralesgarcia/pabsnet
Description: A simple, responsive admin theme with light, dark and system modes.
Version: 1.0.0
Author: Pablo Morales
Author URI: https://lifeofpablo.com
*/

// No direct call
if ( !defined( 'YOURLS_ABSPATH' ) ) die();

/* ---- Page head: swap the default stylesheets for ours ---- */

// Everything YOURLS prints between these two hooks includes its own stylesheets, which we take out.
// If a later version prints them differently they simply stay, underneath ours.
yourls_add_action( 'html_head_meta', 'pabs_theme_head_start' );
function pabs_theme_head_start() {
    global $pabs_theme_buffer;
    ob_start();
    $pabs_theme_buffer = ob_get_level();
}

yourls_add_action( 'html_head', 'pabs_theme_head_end', 1 );
function pabs_theme_head_end() {
    global $pabs_theme_buffer;
    if ( !empty( $pabs_theme_buffer ) && ob_get_level() === $pabs_theme_buffer ) {
        $head = (string) ob_get_clean();
        echo preg_replace( '~<link rel="stylesheet" href="[^"]*/css/(?:style|tablesorter|share|infos|cal)\.css[^"]*"[^>]*>~', '', $head ) ?? $head;
    }
    $pabs_theme_buffer = 0;

    $url = yourls_esc_attr( yourls_plugin_url( __DIR__ ) );
    $css = filemtime( __DIR__ . '/assets/theme.css' );
    $js  = filemtime( __DIR__ . '/assets/theme.js' );
    // The mode is set before anything is drawn, so dark mode never flashes white.
    echo <<<HTML
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
    <meta name="color-scheme" content="light dark" />
    <script>(function(r){var m;try{m=localStorage.getItem('pabs-theme')}catch(e){}
    if(m!=='light'&&m!=='dark')m='system';r.dataset.mode=m;
    r.dataset.theme=m==='system'?(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):m})(document.documentElement)</script>
    <link rel="stylesheet" href="$url/assets/theme.css?v=$css" />
    <script src="$url/assets/theme.js?v=$js"></script>

HTML;
}

/* ---- Navigation ---- */

yourls_add_filter( 'admin_links', 'pabs_theme_links' );
function pabs_theme_links( $links ) {
    global $pabs_theme_links;
    // Stats pages leave these two out; keep the same menu there for whoever is signed in
    if ( defined( 'YOURLS_USER' ) && !yourls_is_admin() ) {
        $links += [
            'tools'   => [ 'url' => yourls_admin_url( 'tools.php' ), 'anchor' => yourls__( 'Tools' ) ],
            'plugins' => [ 'url' => yourls_admin_url( 'plugins.php' ), 'anchor' => '' ],
        ];
    }
    $names = [ 'admin' => yourls__( 'Links' ), 'plugins' => yourls__( 'Plugins' ) ];
    foreach ( $names as $key => $name ) {
        if ( isset( $links[$key] ) ) {
            $links[$key]['anchor'] = $name;
        }
    }
    $pabs_theme_links = $links; // also used by the bottom bar on phones
    $brand = [ 'url' => yourls_admin_url( 'index.php' ), 'anchor' => yourls_esc_html( (string) parse_url( yourls_get_yourls_site(), PHP_URL_HOST ) ) ];
    return [ 'brand' => $brand ] + (array) $links;
}

yourls_add_filter( 'admin_sublinks', 'pabs_theme_sublinks' );
function pabs_theme_sublinks( $sublinks ) {
    global $pabs_theme_sublinks;
    if ( defined( 'YOURLS_USER' ) && !yourls_is_admin() ) {
        $sublinks['plugins'] = yourls_list_plugin_admin_pages();
    }
    $sublinks = array_filter( (array) $sublinks ); // no empty menus
    $pabs_theme_sublinks = $sublinks;
    return $sublinks;
}

// "Hello name (Logout)" becomes an account menu, with Help in it.
yourls_add_filter( 'logout_link', 'pabs_theme_account' );
function pabs_theme_account( $html ) {
    global $pabs_theme_has_account;
    if ( !defined( 'YOURLS_USER' ) || !yourls_is_private() || !preg_match( '/href="([^"]+)"/', (string) $html, $m ) ) {
        return $html;
    }
    $pabs_theme_has_account = true;
    return '<details class="pt-pop"><summary><span class="pt-i pt-i-user"></span><span class="pt-name">' . yourls_esc_html( YOURLS_USER ) . '</span></summary><div class="pt-menu">'
        . '<a href="' . yourls_esc_attr( yourls_get_yourls_site() ) . '/readme.html">' . yourls__( 'Help' ) . '</a>'
        . '<a href="' . $m[1] . '">' . yourls__( 'Logout' ) . '</a></div></details>';
}

yourls_add_filter( 'help_link', 'pabs_theme_help' );
function pabs_theme_help( $html ) {
    global $pabs_theme_has_account;
    return empty( $pabs_theme_has_account ) ? $html : null; // null leaves it out of the bar
}

yourls_add_action( 'admin_menu', 'pabs_theme_mode_menu' );
function pabs_theme_mode_menu() {
    echo '<li id="pt-mode"><details class="pt-pop"><summary aria-label="Color mode" title="Color mode"><span class="pt-i pt-i-mode"></span></summary><div class="pt-menu">';
    foreach ( [ 'system' => 'System', 'light' => 'Light', 'dark' => 'Dark' ] as $mode => $name ) {
        echo '<button type="button" data-set-mode="' . $mode . '" aria-pressed="false"><span class="pt-i pt-i-' . $mode . '"></span>' . $name . '</button>';
    }
    echo '</div></details></li>';
}

// Phones: pages added by plugins, shown on the Plugins pages because the bottom bar has no submenus.
yourls_add_action( 'admin_notices', 'pabs_theme_plugin_pages', 1 );
function pabs_theme_plugin_pages() {
    global $pabs_theme_sublinks;
    if ( empty( $pabs_theme_sublinks['plugins'] ) || strpos( (string) yourls_get_html_context(), 'plugin' ) !== 0 ) {
        return;
    }
    echo '<nav class="pt-sub" aria-label="Plugin pages">';
    foreach ( $pabs_theme_sublinks['plugins'] as $page ) {
        echo '<a href="' . yourls_esc_attr( $page['url'] ) . '">' . yourls_esc_html( $page['anchor'] ) . '</a>';
    }
    echo '</nav>';
}

yourls_add_action( 'html_footer', 'pabs_theme_bottom_bar' );
function pabs_theme_bottom_bar() {
    global $pabs_theme_links;
    if ( empty( $pabs_theme_links ) ) {
        return;
    }
    echo '<nav class="pt-tabs" aria-label="Main">';
    foreach ( $pabs_theme_links as $key => $link ) {
        if ( isset( $link['url'] ) ) {
            $key = yourls_esc_attr( $key );
            echo '<a class="pt-tab-' . $key . '" href="' . yourls_esc_attr( $link['url'] ) . '"><span class="pt-i pt-i-' . $key . '"></span>' . ( $link['anchor'] ?? $key ) . '</a>';
        }
    }
    echo '</nav>';
}

/* ---- Links page ---- */

// Same fields, ids and button as YOURLS, so its own script keeps doing the work.
yourls_add_filter( 'shunt_html_addnew', 'pabs_theme_add_form', 10, 3 );
function pabs_theme_add_form( $pre, $url = '', $keyword = '' ) {
    // "Not replaced yet" is false in YOURLS 1.10.0 and a special value in later versions
    if ( $pre !== false && !( function_exists( 'yourls_shunt_default' ) && $pre === yourls_shunt_default() ) ) {
        return $pre; // another plugin already replaced the form
    }
    ?>
    <main role="main">
    <div id="new_url">
        <form id="new_url_form" action="" method="get">
            <label class="pt-sr" for="add-url"><?php yourls_e( 'Enter the URL' ); ?></label>
            <input type="text" inputmode="url" id="add-url" name="url" value="<?php echo yourls_esc_attr( (string) $url ); ?>" class="text" placeholder="Paste a long URL" autocapitalize="off" autocorrect="off" spellcheck="false" />
            <label class="pt-sr" for="add-keyword"><?php yourls_e( 'Custom short URL' ); ?></label>
            <input type="text" id="add-keyword" name="keyword" value="<?php echo yourls_esc_attr( (string) $keyword ); ?>" class="text" placeholder="Custom name (optional)" autocapitalize="off" autocorrect="off" spellcheck="false" />
            <?php yourls_nonce_field( 'add_url', 'nonce-add' ); ?>
            <input type="button" id="add-button" name="add-button" value="Shorten" class="button primary" onclick="add_link();" />
        </form>
        <div id="feedback" style="display:none"></div>
        <?php yourls_do_action( 'html_addnew' ); ?>
    </div>
    <?php
    return true;
}

// The four buttons and the IP address go in one menu per link.
yourls_add_filter( 'action_links', 'pabs_theme_row_menu', 10, 6 );
function pabs_theme_row_menu( $links, $keyword = '', $url = '', $ip = '', $clicks = 0, $timestamp = 0 ) {
    $added = yourls_date_i18n( yourls_get_datetime_format( yourls__( 'M d, Y H:i' ) ), yourls_get_timestamp( $timestamp ) );
    return '<details class="pt-pop pt-row"><summary aria-label="Actions for ' . yourls_esc_attr( $keyword ) . '"><span class="pt-i pt-i-more"></span></summary><div class="pt-menu">'
        . $links . '<p>Added ' . yourls_esc_html( $added ) . '<br/>IP ' . yourls_esc_html( yourls_sanitize_ip( $ip ) ?: 'unknown' ) . '</p></div></details>';
}

yourls_add_filter( 'table_add_row_cell_array', 'pabs_theme_cells', 10, 7 );
function pabs_theme_cells( $cells, $keyword = '', $url = '', $title = '', $ip = '', $clicks = 0, $timestamp = 0 ) {
    if ( isset( $cells['timestamp']['date'] ) ) {
        $cells['timestamp']['date'] = yourls_date_i18n( 'M j, Y', yourls_get_timestamp( $timestamp ) ); // the time is in the ⋯ menu
    }
    // Without a title YOURLS shows the address twice; show the site name first instead.
    $host = parse_url( (string) $url, PHP_URL_HOST );
    if ( isset( $cells['url']['title_html'] ) && $host && ( $title === '' || $title === $url ) ) {
        $cells['url']['title_html'] = yourls_esc_html( $host );
    }
    return $cells;
}

yourls_add_filter( 'table_head_cells', 'pabs_theme_head_cells' );
function pabs_theme_head_cells( $cells ) {
    $names = [ 'shorturl' => 'Short link', 'longurl' => 'Goes to', 'date' => 'Added', 'actions' => '<span class="pt-sr">' . yourls__( 'Actions' ) . '</span>' ];
    return array_replace( $cells, array_intersect_key( $names, $cells ) );
}

// Runs right after the table, so the search box is above the list before the page is shown.
yourls_add_action( 'admin_page_after_table', 'pabs_theme_after_table' );
function pabs_theme_after_table() {
    echo '<script>window.pabsTheme && pabsTheme.search();</script>';
}

/* ---- Stats page: charts in the theme's blue ---- */

yourls_add_filter( 'stats_line_options', 'pabs_theme_line_chart' );
function pabs_theme_line_chart( $options ) {
    $options['colors'] = "['#1a6496']";
    return $options;
}
