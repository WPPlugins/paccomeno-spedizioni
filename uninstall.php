<?php
// Disinstallazione: toglie impostazioni, listino, contatori e la memoria dei preventivi.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

foreach (['paccomeno_impostazioni', 'paccomeno_listino', 'paccomeno_ripieghi', 'pms_impostazioni', 'pms_listino', 'pms_ripieghi'] as $paccomeno_opzione) {
    delete_option($paccomeno_opzione);
}
wp_clear_scheduled_hook('paccomeno_aggiorna_giorno');
wp_clear_scheduled_hook('pms_aggiorna_giorno');

global $wpdb;
// I transient dei preventivi (paccomeno_q_*) e del freno per visitatore (paccomeno_ip_*): scadono da soli, qui si tolgono subito.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('_transient_paccomeno_') . '%',
    $wpdb->esc_like('_transient_timeout_paccomeno_') . '%',
    $wpdb->esc_like('_transient_pms_') . '%',
    $wpdb->esc_like('_transient_timeout_pms_') . '%'
));
