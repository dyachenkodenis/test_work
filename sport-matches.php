<?php
/**
 * Plugin Name: Sport Matches
 * Description: Плагин для импорта данных на вебсайт по тз
 * Version: 1.1.0
 * Author: Denis
 */

if (!defined('ABSPATH')) {
    exit;
}

class Sport_Matches_Plugin
{
    const POST_TYPE = 'sport_match';
    const CACHE_TTL = 600; // 10 минут

    public function __construct()
    {
        add_action('init', [$this, 'register_post_type']);
        add_action('add_meta_boxes', [$this, 'add_meta_boxes']);
        add_action('save_post', [$this, 'save_match_meta']);

        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_menu', [$this, 'add_admin_submenu']);

        add_shortcode('matches', [$this, 'matches_shortcode']);

        add_action('rest_api_init', [$this, 'register_rest_routes']);

        add_action('save_post_' . self::POST_TYPE, [$this, 'clear_matches_cache']);
        add_action('deleted_post', [$this, 'clear_matches_cache_on_delete']);
    }

    public function register_post_type(): void
    {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name'               => 'Матчи',
                'singular_name'      => 'Матч',
                'add_new'            => 'Добавить матч',
                'add_new_item'       => 'Добавить новый матч',
                'edit_item'          => 'Редактировать матч',
                'new_item'           => 'Новый матч',
                'view_item'          => 'Просмотреть матч',
                'search_items'       => 'Искать матчи',
                'not_found'          => 'Матчи не найдены',
                'not_found_in_trash' => 'В корзине матчей нет',
                'menu_name'          => 'Матчи',
            ],
            'public'       => false,
            'show_ui'      => true,
            'show_in_menu' => false,
            'supports'     => ['title'],
            'menu_icon'    => 'dashicons-tickets-alt',
            'has_archive'  => false,
            'rewrite'      => false,
            'show_in_rest' => false,
        ]);
    }

    public function add_admin_menu(): void
    {
        add_menu_page(
            'Матчи',
            'Матчи',
            'manage_options',
            'edit.php?post_type=' . self::POST_TYPE,
            '',
            'dashicons-tickets-alt',
            20
        );
    }

    public function add_admin_submenu(): void
    {
        add_submenu_page(
            'edit.php?post_type=' . self::POST_TYPE,
            'Импорт JSON',
            'Импорт JSON',
            'manage_options',
            'sport-matches-import',
            [$this, 'render_import_page']
        );
    }

    public function add_meta_boxes(): void
    {
        add_meta_box(
            'sport_match_details',
            'Данные матча',
            [$this, 'render_meta_box'],
            self::POST_TYPE,
            'normal',
            'high'
        );
    }

    public function render_meta_box(\WP_Post $post): void
    {
        wp_nonce_field('sport_match_save_meta', 'sport_match_nonce');

        $team1      = get_post_meta($post->ID, '_team1', true);
        $team2      = get_post_meta($post->ID, '_team2', true);
        $match_date = get_post_meta($post->ID, '_match_date', true);
        $odds       = get_post_meta($post->ID, '_odds', true);
        $league     = get_post_meta($post->ID, '_league', true);
        ?>
        <table class="form-table">
            <tr>
                <th><label for="team1">Команда 1</label></th>
                <td><input type="text" name="team1" id="team1" value="<?php echo esc_attr($team1); ?>" class="regular-text"></td>
            </tr>
            <tr>
                <th><label for="team2">Команда 2</label></th>
                <td><input type="text" name="team2" id="team2" value="<?php echo esc_attr($team2); ?>" class="regular-text"></td>
            </tr>
            <tr>
                <th><label for="match_date">Дата</label></th>
                <td><input type="datetime-local" name="match_date" id="match_date" value="<?php echo esc_attr($match_date); ?>"></td>
            </tr>
            <tr>
                <th><label for="odds">Коэффициент</label></th>
                <td><input type="text" name="odds" id="odds" value="<?php echo esc_attr($odds); ?>" class="regular-text"></td>
            </tr>
            <tr>
                <th><label for="league">Лига</label></th>
                <td><input type="text" name="league" id="league" value="<?php echo esc_attr($league); ?>" class="regular-text" placeholder="premier-league"></td>
            </tr>
        </table>
        <?php
    }

    private function match_exists(string $team1, string $team2, string $match_date, string $league = ''): bool
    {
        return (bool) $this->get_existing_match_id($team1, $team2, $match_date, $league);
    }

    private function get_existing_match_id(string $team1, string $team2, string $match_date, string $league = ''): int
    {
        $meta_query = [
            'relation' => 'AND',
            [
                'key'   => '_team1',
                'value' => $team1,
            ],
            [
                'key'   => '_team2',
                'value' => $team2,
            ],
            [
                'key'   => '_match_date',
                'value' => $match_date,
            ],
        ];

        if ($league !== '') {
            $meta_query[] = [
                'key'   => '_league',
                'value' => $league,
            ];
        }

        $query = new \WP_Query([
            'post_type'      => self::POST_TYPE,
            'post_status'    => ['publish', 'draft', 'pending', 'future', 'private'],
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => $meta_query,
        ]);

        return !empty($query->posts) ? (int) $query->posts[0] : 0;
    }

    public function save_match_meta(int $post_id): void
    {
        if (!isset($_POST['sport_match_nonce']) || !wp_verify_nonce($_POST['sport_match_nonce'], 'sport_match_save_meta')) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (get_post_type($post_id) !== self::POST_TYPE) {
            return;
        }

        $team1      = isset($_POST['team1']) ? trim(sanitize_text_field(wp_unslash($_POST['team1']))) : '';
        $team2      = isset($_POST['team2']) ? trim(sanitize_text_field(wp_unslash($_POST['team2']))) : '';
        $match_date = isset($_POST['match_date']) ? trim(sanitize_text_field(wp_unslash($_POST['match_date']))) : '';
        $odds       = isset($_POST['odds']) ? trim(sanitize_text_field(wp_unslash($_POST['odds']))) : '';
        $league     = isset($_POST['league']) ? sanitize_title(trim(wp_unslash($_POST['league']))) : '';

        $existing_match_id = $this->get_existing_match_id($team1, $team2, $match_date, $league);
        if ($existing_match_id && $existing_match_id !== $post_id) {
            return;
        }

        update_post_meta($post_id, '_team1', $team1);
        update_post_meta($post_id, '_team2', $team2);
        update_post_meta($post_id, '_match_date', $match_date);
        update_post_meta($post_id, '_odds', $odds);
        update_post_meta($post_id, '_league', $league);

        remove_action('save_post', [$this, 'save_match_meta']);

        wp_update_post([
            'ID'         => $post_id,
            'post_title' => trim($team1 . ' vs ' . $team2),
        ]);

        add_action('save_post', [$this, 'save_match_meta']);
    }

    public function matches_shortcode(array $atts): string
    {
        $atts = shortcode_atts([
            'league' => '',
            'limit'  => 5,
        ], $atts, 'matches');

        $league = sanitize_title($atts['league']);
        $limit  = max(1, (int) $atts['limit']);

        $cache_key = 'sport_matches_shortcode_' . md5($league . '_' . $limit);
        $matches   = get_transient($cache_key);

        if ($matches === false) {
            $matches = $this->get_matches([
                'league' => $league,
                'limit'  => $limit,
            ]);

            set_transient($cache_key, $matches, self::CACHE_TTL);
        }

        if (empty($matches)) {
            return '<p>Матчи не найдены.</p>';
        }

        ob_start();
        echo '<div class="sport-matches-list">';
        echo '<ul>';

        foreach ($matches as $match) {
            echo '<li>';
            echo '<strong>' . esc_html($match['team1']) . '</strong> vs <strong>' . esc_html($match['team2']) . '</strong>';
            echo ' — ' . esc_html($match['league']);
            echo ' — ' . esc_html($match['match_date']);
            echo ' — коэффициент: ' . esc_html($match['odds']);
            echo '</li>';
        }

        echo '</ul>';
        echo '</div>';

        return ob_get_clean();
    }

    public function register_rest_routes(): void
    {
        register_rest_route('sport/v1', '/matches', [
            [
                'methods'  => 'GET',
                'callback' => [$this, 'rest_get_matches'],
                'permission_callback' => '__return_true',
                'args' => [
                    'league' => [
                        'required' => false,
                        'sanitize_callback' => 'sanitize_title',
                    ],
                    'date' => [
                        'required' => false,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'limit' => [
                        'required' => false,
                        'default' => 10,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ],
            [
                'methods'  => 'POST',
                'callback' => [$this, 'rest_create_match'],
                'permission_callback' => function () {
                    return current_user_can('manage_options');
                },
                'args' => [
                    'team1' => ['required' => true],
                    'team2' => ['required' => true],
                    'date' => ['required' => true],
                    'league' => ['required' => true],
                    'odds' => ['required' => false],
                ],
            ],
        ]);
    }

    public function rest_get_matches(\WP_REST_Request $request): \WP_REST_Response
    {
        $league = $request->get_param('league');
        $date   = $request->get_param('date');
        $limit  = max(1, (int) $request->get_param('limit'));

        $cache_key = 'sport_matches_rest_' . md5($league . '_' . $date . '_' . $limit);
        $matches   = get_transient($cache_key);

        if ($matches === false) {
            $matches = $this->get_matches([
                'league' => $league,
                'date'   => $date,
                'limit'  => $limit,
            ]);

            set_transient($cache_key, $matches, self::CACHE_TTL);
        }

        return new \WP_REST_Response([
            'success' => true,
            'count'   => count($matches),
            'data'    => $matches,
        ], 200);
    }

    public function rest_create_match(\WP_REST_Request $request): \WP_REST_Response
    {
        $team1      = trim(sanitize_text_field($request->get_param('team1')));
        $team2      = trim(sanitize_text_field($request->get_param('team2')));
        $match_date = trim(sanitize_text_field($request->get_param('date')));
        $odds       = trim(sanitize_text_field($request->get_param('odds')));
        $league     = sanitize_title(trim((string) $request->get_param('league')));

        if (!$team1 || !$team2 || !$match_date || !$league) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Не заполнены обязательные поля.',
            ], 400);
        }

        if (mb_strtolower($team1) === mb_strtolower($team2)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Команда 1 и Команда 2 не должны совпадать.',
            ], 400);
        }

        if ($odds !== '' && (!is_numeric($odds) || (float) $odds <= 0)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Коэффициент должен быть положительным числом.',
            ], 400);
        }

        if (!$this->is_valid_match_date($match_date)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Неверный формат даты. Ожидается YYYY-MM-DDTHH:MM.',
            ], 400);
        }
        if ($this->match_exists($team1, $team2, $match_date, $league)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'Дубликат матча: запись с такими командами и датой уже существует.',
            ], 409);
        }

        $post_id = wp_insert_post([
            'post_type'   => self::POST_TYPE,
            'post_status' => 'publish',
            'post_title'  => $team1 . ' vs ' . $team2,
        ]);

        if (is_wp_error($post_id)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => $post_id->get_error_message(),
            ], 500);
        }

        update_post_meta($post_id, '_team1', $team1);
        update_post_meta($post_id, '_team2', $team2);
        update_post_meta($post_id, '_match_date', $match_date);
        update_post_meta($post_id, '_odds', $odds);
        update_post_meta($post_id, '_league', $league);

        $this->clear_matches_cache();

        return new \WP_REST_Response([
            'success' => true,
            'id'      => $post_id,
        ], 201);
    }

    private function get_matches(array $filters = []): array
    {
        $meta_query = ['relation' => 'AND'];

        if (!empty($filters['league'])) {
            $meta_query[] = [
                'key'   => '_league',
                'value' => $filters['league'],
            ];
        }

        if (!empty($filters['date'])) {
            $start = $filters['date'] . 'T00:00';
            $end   = $filters['date'] . 'T23:59';

            $meta_query[] = [
                'key'     => '_match_date',
                'value'   => [$start, $end],
                'compare' => 'BETWEEN',
                'type'    => 'CHAR',
            ];
        }

        $query = new \WP_Query([
            'post_type'      => self::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => !empty($filters['limit']) ? (int) $filters['limit'] : 10,
            'meta_query'     => count($meta_query) > 1 ? $meta_query : [],
            'meta_key'       => '_match_date',
            'orderby'        => 'meta_value',
            'order'          => 'ASC',
        ]);

        $result = [];

        foreach ($query->posts as $post) {
            $result[] = [
                'id'         => $post->ID,
                'team1'      => get_post_meta($post->ID, '_team1', true),
                'team2'      => get_post_meta($post->ID, '_team2', true),
                'match_date' => get_post_meta($post->ID, '_match_date', true),
                'odds'       => get_post_meta($post->ID, '_odds', true),
                'league'     => get_post_meta($post->ID, '_league', true),
            ];
        }

        wp_reset_postdata();

        return $result;
    }

    
    public function render_import_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die('Недостаточно прав.');
    }

    ?>
    <div class="wrap">
        <h1>Импорт матчей из JSON</h1>

        <div style="background:#fff;border:1px solid #ccd0d4;padding:15px;margin:20px 0;">
            <h2>Требуемая структура JSON</h2>
            <p>Файл или URL должны содержать массив объектов со следующими полями:</p>
<pre>[
  {
    "team1": "Manchester United",
    "team2": "Liverpool",
    "date": "2026-04-22T18:30",
    "odds": "1.85",
    "league": "premier-league"
  }
]</pre>
            <p><strong>Обязательные поля:</strong> <code>team1</code>, <code>team2</code>, <code>date</code>, <code>league</code></p>
            <p><strong>Формат даты:</strong> <code>YYYY-MM-DDTHH:MM</code></p>
            <p><strong>Пример:</strong> <code>2026-04-22T18:30</code></p>
            <p>Можно импортировать либо через загрузку файла, либо по прямой ссылке на JSON.</p>
        </div>
        <h1>Способы импорта:</h1>
        <form method="post" enctype="multipart/form-data" style="background:#fff;border:1px solid #ccd0d4;padding:15px;margin-bottom:20px;">
            <h2>Вариант 1. Загрузка JSON-файла</h2>
            <?php wp_nonce_field('sport_matches_import_json_file', 'sport_matches_import_file_nonce'); ?>

            <table class="form-table">
                <tr>
                    <th scope="row"><label for="matches_json">JSON файл</label></th>
                    <td>
                        <input type="file" name="matches_json" id="matches_json" accept=".json,application/json" required>
                    </td>
                </tr>
            </table>

            <input type="hidden" name="import_source" value="file">
            <?php submit_button('Импортировать из файла'); ?>
        </form>

        <form method="post" style="background:#fff;border:1px solid #ccd0d4;padding:15px;">
            <h2>Вариант 2. Импорт по URL</h2>
            <?php wp_nonce_field('sport_matches_import_json_url', 'sport_matches_import_url_nonce'); ?>

            <table class="form-table">
                <tr>
                    <th scope="row"><label for="matches_json_url">Ссылка на JSON</label></th>
                    <td>
                        <input type="url" name="matches_json_url" id="matches_json_url" class="regular-text" placeholder="https://example.com/matches.json" required>
                        <p class="description">Укажи прямую ссылку на JSON-файл с матчами.</p>
                    </td>
                </tr>
            </table>

            <input type="hidden" name="import_source" value="url">
            <?php submit_button('Импортировать по ссылке'); ?>
        </form>
    </div>
    <?php

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_source'])) {
        $import_source = sanitize_text_field(wp_unslash($_POST['import_source']));

        if (
            $import_source === 'file'
            && isset($_POST['sport_matches_import_file_nonce'])
            && wp_verify_nonce($_POST['sport_matches_import_file_nonce'], 'sport_matches_import_json_file')
        ) {
            $this->handle_json_import_file();
        }

        if (
            $import_source === 'url'
            && isset($_POST['sport_matches_import_url_nonce'])
            && wp_verify_nonce($_POST['sport_matches_import_url_nonce'], 'sport_matches_import_json_url')
        ) {
            $this->handle_json_import_url();
        }
    }
}

    private function handle_json_import_file(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (empty($_FILES['matches_json']['tmp_name'])) {
            echo '<div class="notice notice-error"><p>Файл не загружен.</p></div>';
            return;
        }

        $file = $_FILES['matches_json'];

        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            echo '<div class="notice notice-error"><p>Ошибка загрузки файла.</p></div>';
            return;
        }

        $contents = file_get_contents($file['tmp_name']);
        $data     = json_decode($contents, true);

        if (!is_array($data)) {
            echo '<div class="notice notice-error"><p>JSON некорректен: корневой элемент должен быть массивом объектов.</p></div>';
            return;
        }

        $this->process_imported_matches($data);
    }

    private function process_imported_matches(array $data): void
{
    $inserted = 0;
    $skipped  = 0;
    $errors   = [];

    foreach ($data as $index => $item) {
        if (!is_array($item)) {
            $skipped++;
            $errors[] = 'Элемент #' . ($index + 1) . ' не является объектом.';
            continue;
        }

        $team1  = isset($item['team1']) ? trim(sanitize_text_field($item['team1'])) : '';
        $team2  = isset($item['team2']) ? trim(sanitize_text_field($item['team2'])) : '';
        $date   = isset($item['date']) ? trim(sanitize_text_field($item['date'])) : '';
        $odds   = isset($item['odds']) ? trim(sanitize_text_field($item['odds'])) : '';
        $league = isset($item['league']) ? sanitize_title(trim($item['league'])) : '';

        if (!$team1 || !$team2 || !$date || !$league) {
            $skipped++;
            $errors[] = 'Элемент #' . ($index + 1) . ': отсутствуют обязательные поля.';
            continue;
        }

        if (!$this->is_valid_match_date($date)) {
            $skipped++;
            $errors[] = 'Элемент #' . ($index + 1) . ': неверный формат даты. Ожидается YYYY-MM-DDTHH:MM.';
            continue;
        }

        $request = new \WP_REST_Request('POST', '/sport/v1/matches');
        $request->set_param('team1', $team1);
        $request->set_param('team2', $team2);
        $request->set_param('date', $date);
        $request->set_param('odds', $odds);
        $request->set_param('league', $league);

        $response = $this->rest_create_match($request);
        $code     = $response->get_status();

        if ($code >= 200 && $code < 300) {
            $inserted++;
        } else {
            $skipped++;
            $response_data = $response->get_data();
            $errors[] = 'Элемент #' . ($index + 1) . ': ' . (!empty($response_data['message']) ? $response_data['message'] : 'ошибка импорта');
        }
    }

    echo '<div class="notice notice-success"><p>Импорт завершён. Добавлено: ' . (int) $inserted . '. Пропущено: ' . (int) $skipped . '.</p></div>';

    if (!empty($errors)) {
        echo '<div class="notice notice-warning"><p><strong>Ошибки:</strong></p><ul style="list-style:disc;padding-left:20px;">';
        foreach ($errors as $error) {
            echo '<li>' . esc_html($error) . '</li>';
        }
        echo '</ul></div>';
    }
}

    private function handle_json_import_url(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $url = isset($_POST['matches_json_url']) ? esc_url_raw(wp_unslash($_POST['matches_json_url'])) : '';

    if (!$url) {
        echo '<div class="notice notice-error"><p>Ссылка на JSON не указана.</p></div>';
        return;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        echo '<div class="notice notice-error"><p>Указана некорректная ссылка.</p></div>';
        return;
    }

    $response = wp_remote_get($url, [
        'timeout' => 20,
        'redirection' => 3,
    ]);

    if (is_wp_error($response)) {
        echo '<div class="notice notice-error"><p>Ошибка загрузки JSON по ссылке: ' . esc_html($response->get_error_message()) . '</p></div>';
        return;
    }

    $code = wp_remote_retrieve_response_code($response);

    if ($code !== 200) {
        echo '<div class="notice notice-error"><p>Не удалось получить JSON. HTTP код: ' . (int) $code . '.</p></div>';
        return;
    }

    $body = wp_remote_retrieve_body($response);

    if ($body === '') {
        echo '<div class="notice notice-error"><p>Ответ по ссылке пустой.</p></div>';
        return;
    }

    $data = json_decode($body, true);

    if (!is_array($data)) {
        echo '<div class="notice notice-error"><p>По указанной ссылке получен некорректный JSON. Корневой элемент должен быть массивом объектов.</p></div>';
        return;
    }

    $this->process_imported_matches($data);
}

    private function is_valid_match_date(string $date): bool
    {
        $dt = \DateTime::createFromFormat('Y-m-d\TH:i', $date);
        return $dt && $dt->format('Y-m-d\TH:i') === $date;
    }

    public function clear_matches_cache(): void
    {
        global $wpdb;

        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_sport_matches_%'
             OR option_name LIKE '_transient_timeout_sport_matches_%'"
        );
    }

    public function clear_matches_cache_on_delete(int $post_id): void
    {
        if (get_post_type($post_id) === self::POST_TYPE) {
            $this->clear_matches_cache();
        }
    }
}

new Sport_Matches_Plugin();