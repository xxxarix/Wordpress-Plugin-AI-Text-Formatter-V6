<?php
/**
 * Plugin Name: AI Formátovač Textu (Classic V6)
 * Description: Verze pro Klasický editor. Mezititulky jako poutavé háčky (3-6 slov), Zdroj na konec.
 * Version: 6.0
 * Author: AI Assistant
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// 1. Settings
add_action( 'admin_menu', 'ai_formatter_menu' );
function ai_formatter_menu() {
    add_options_page( 'AI Formátovač', 'AI Formátovač', 'manage_options', 'ai-formatter', 'ai_formatter_page' );
}

function ai_formatter_page() {
    if ( isset($_POST['ai_api_key']) ) {
        update_option('ai_api_key', sanitize_text_field($_POST['ai_api_key']));
        update_option('ai_model', sanitize_text_field($_POST['ai_model']));
        echo '<div class="updated"><p>Nastavení uloženo.</p></div>';
    }
    $key = get_option('ai_api_key');
    $mod = get_option('ai_model', 'google/gemini-2.0-flash-001');
    ?>
    <div class="wrap">
        <h1>Nastavení AI Formátovače (v6 - Kreativní mezititulky)</h1>
        <form method="post">
            <table class="form-table">
                <tr><th>OpenRouter API Klíč</th><td><input type="password" name="ai_api_key" value="<?php echo esc_attr($key); ?>" style="width:400px;"></td></tr>
                <tr><th>Model</th><td><input type="text" name="ai_model" value="<?php echo esc_attr($mod); ?>" style="width:400px;"></td></tr>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

// 2. Meta Box
add_action( 'add_meta_boxes', function() {
    add_meta_box( 'ai_format_box', 'AI Formátování', 'ai_format_box_html', ['post', 'page'], 'normal', 'high' );
});

function ai_format_box_html() {
    ?>
    <div style="padding:10px; background:#f0f6fb; border:1px solid #ccd0d4;">
        <p>AI naformátuje text: Úvod tučně, poutavé mezititulky (otázky/zajímavosti), zdroje na konci.</p>
        <button type="button" id="js-ai-format-btn" class="button button-primary">Formátovat článek</button>
        <span id="ai-status" style="margin-left:10px; font-weight:bold; color:#0073aa;"></span>
    </div>
    <script>
    jQuery(document).ready(function($) {
        $('#js-ai-format-btn').on('click', function() {
            var btn = $(this);
            var status = $('#ai-status');
            var content = '';
            
            if (window.tinyMCE && tinyMCE.get('content') && !tinyMCE.get('content').isHidden()) {
                content = tinyMCE.get('content').getContent();
            } else {
                content = $('#content').val();
            }

            if (!content) { alert('Editor je prázdný!'); return; }

            btn.prop('disabled', true).text('Pracuji...');
            status.text('Generuji poutavý obsah...');

            $.ajax({
                url: '<?php echo esc_url_raw( rest_url( 'ai-format/v1/process' ) ); ?>',
                method: 'POST',
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', '<?php echo wp_create_nonce( 'wp_rest' ); ?>'); },
                contentType: 'application/json',
                data: JSON.stringify({ content: content }),
                success: function(res) {
                    if (res.content) {
                        var cleanContent = res.content.replace(/^```html\s*/i, '').replace(/```$/i, '').trim();
                        if (window.tinyMCE && tinyMCE.get('content') && !tinyMCE.get('content').isHidden()) {
                            tinyMCE.get('content').setContent(cleanContent);
                        } else {
                            $('#content').val(cleanContent);
                        }
                        status.text('Hotovo!');
                    } else {
                        alert('Chyba: ' + (res.message || 'Neznámá chyba'));
                    }
                },
                error: function() { alert('Chyba komunikace s API.'); },
                complete: function() { 
                    btn.prop('disabled', false).text('Formátovat článek');
                    setTimeout(function(){ status.text(''); }, 3000);
                }
            });
        });
    });
    </script>
    <?php
}

// 3. API Handler
add_action( 'rest_api_init', function () {
    register_rest_route( 'ai-format/v1', '/process', [
        'methods' => 'POST',
        'callback' => 'ai_format_api_callback',
        'permission_callback' => function() { return current_user_can('edit_posts'); }
    ]);
});

function ai_format_api_callback( $request ) {
    $content = $request->get_param('content');
    $api_key = get_option('ai_api_key');
    $model   = get_option('ai_model', 'google/gemini-2.0-flash-001');

    if (empty($api_key)) return ['message' => 'Chybí API klíč.'];

    $prompt = "Jsi expert na český copywriting a webovou žurnalistiku. Tvým úkolem je naformátovat článek tak, aby byl maximálně čtivý.\n" .
              "1. ÚVOD: Celý první odstavec (perex) dej do tagu <strong>.\n" .
              "2. ZVÝRAZNĚNÍ: V každém dalším odstavci vyber 2 až 3 klíčové pasáže a dej je do <strong>.\n" .
              "3. MEZITITULKY (H2): Vlož do textu celkem 3 až 4 mezititulky (tag <h2>).\n" .
              "   - POUTAVÝ OBSAH: Mezititulek nesmí být nudné shrnutí. Musí vystihovat podstatu následujících 1-2 odstavců poutavě - vytáhni zajímavost, polož řečnickou otázku nebo vytvoř háček, který nutí číst dál.\n" .
              "   - STRIKTNÍ UMÍSTĚNÍ: První mezititulek NESMÍ být hned po úvodním tučném odstavci. Musí následovat alespoň 2 běžné odstavce textu.\n" .
              "   - TECHNICKÉ PARAMETRY: Délka 3 až 6 slov. První písmeno velké, zbytek malými. Zásadně bez tečky na konci.\n" .
              "4. ZDROJE: Pokud se na konci nachází slovo 'Zdroj:' nebo 'Zdroje:', vlož jej jako samostatný odstavec <p> na úplný konec.\n" .
              "STRIKTNÍ PRAVIDLO: Odpovídej POUZE čistým HTML kódem. Žádné komentáře, žádné Markdown značky jako ```html.";

    $response = wp_remote_post('https://openrouter.ai/api/v1/chat/completions', [
        'timeout' => 90,
        'headers' => [
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json'
        ],
        'body' => wp_json_encode([
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $prompt],
                ['role' => 'user', 'content' => $content]
            ]
        ])
    ]);

    if (is_wp_error($response)) return ['message' => $response->get_error_message()];
    $body = json_decode(wp_remote_retrieve_body($response), true);
    return ['content' => $body['choices'][0]['message']['content']];
}
?>
