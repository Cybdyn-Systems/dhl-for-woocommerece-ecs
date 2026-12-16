<?php

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

if (!class_exists('PR_DHL_WC_Label_Folder')) :

	/**
	 * Warns the shop when the folder with the DHL labels can be accessed from the internet.
	 *
	 * The folder is protected by an .htaccess file, which servers like IIS and Nginx ignore.
	 */
	class PR_DHL_WC_Label_Folder
	{
		const ACTION = 'pr_dhl_check_label_folder';

		/**
		 * The option with the result of the last check.
		 */
		const OPTION = 'pr_dhl_label_folder_access';

		public function __construct()
		{
			add_action('admin_notices', array($this, 'render_notice'));
			add_action('admin_post_' . self::ACTION, array($this, 'process_check_again'));
		}

		/**
		 * Shows the warning, after checking the folder if that was not done recently.
		 */
		public function render_notice()
		{
			if (!current_user_can('manage_woocommerce')) {
				return;
			}

			$folder_url = PR_DHL()->get_dhl_label_folder_url();

			if (empty($folder_url)) {
				return;
			}

			$result = $this->get_last_result($folder_url);
			$max_age = $result['public'] === false && !$result['failed'] ? DAY_IN_SECONDS : HOUR_IN_SECONDS;

			if (time() - $result['time'] > $max_age) {
				$result = $this->check($folder_url);
			}

			if ($result['public']) {
				$this->render_public_notice($folder_url, $result['failed']);
			} elseif ($result['public'] === null && !$GLOBALS['is_apache']) {
				$this->render_unknown_notice($folder_url);
			}
		}

		/**
		 * Shows that the folder can be accessed.
		 *
		 * @param string $folder_url The URL of the folder.
		 * @param bool $has_failed Whether the last check had no clear result, so that this is an earlier one.
		 */
		protected function render_public_notice($folder_url, $has_failed)
		{
			?>
			<div class="notice notice-error is-dismissible">
				<p>
					<strong><?php esc_html_e('Your DHL labels can be accessed from the internet without logging in.', 'dhl-for-woocommerce'); ?></strong>
				</p>
				<p>
					<?php
					printf(
						esc_html__('Anyone who knows or guesses the address of a file in %s can open it. The files contain personal details of your customers, such as names and addresses. The folder is protected by an .htaccess file, but your server ignores it.', 'dhl-for-woocommerce'),
						'<code>' . esc_html($folder_url) . '</code>'
					);
					?>
				</p>
				<?php $this->render_advice(); ?>
				<?php if ($has_failed) : ?>
					<p>
						<?php esc_html_e('The last check could not be completed, so this is the result of an earlier one.', 'dhl-for-woocommerce'); ?>
					</p>
				<?php endif; ?>
				<?php $this->render_check_button(); ?>
			</div>
			<?php
		}

		/**
		 * Shows that it is not known whether the folder can be accessed, for servers that ignore the .htaccess file.
		 *
		 * @param string $folder_url The URL of the folder.
		 */
		protected function render_unknown_notice($folder_url)
		{
			?>
			<div class="notice notice-warning is-dismissible">
				<p>
					<?php
					printf(
						esc_html__('The plugin could not check whether your DHL labels in %s can be accessed from the internet. Your server does not seem to use the .htaccess file that protects them.', 'dhl-for-woocommerce'),
						'<code>' . esc_html($folder_url) . '</code>'
					);
					?>
				</p>
				<?php $this->render_advice(); ?>
				<?php $this->render_check_button(); ?>
			</div>
			<?php
		}

		protected function render_advice()
		{
			?>
			<p>
				<?php esc_html_e('Ask your server administrator to block web access to this folder, for example in IIS or Nginx. If you use a CDN such as Cloudflare, clear its cache afterwards. You can still download labels from your orders when the folder is blocked.', 'dhl-for-woocommerce'); ?>
			</p>
			<?php
		}

		protected function render_check_button()
		{
			$check_url = wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION), self::ACTION);

			?>
			<p>
				<a href="<?php echo esc_url($check_url); ?>" class="button"><?php esc_html_e('Check again', 'dhl-for-woocommerce'); ?></a>
			</p>
			<?php
		}

		/**
		 * Checks the folder right away, for when the server was changed.
		 */
		public function process_check_again()
		{
			if (!current_user_can('manage_woocommerce')) {
				wp_die(esc_html__('You are not allowed to view this page.', 'dhl-for-woocommerce'), '', array('response' => 403));
			}

			check_admin_referer(self::ACTION);

			$folder_url = PR_DHL()->get_dhl_label_folder_url();

			if (!empty($folder_url)) {
				$this->check($folder_url);
			}

			$referer = wp_get_referer();
			wp_safe_redirect($referer ? $referer : admin_url());
			exit;
		}

		/**
		 * Retrieves the result of the last check.
		 *
		 * @param string $folder_url The URL of the folder. Results for another URL are not used, e.g. after a move.
		 *
		 * @return array Whether the folder is "public" (null if that was never clear), whether the last check has "failed",
		 *               the "time" and the "url".
		 */
		protected function get_last_result($folder_url)
		{
			$result = get_option(self::OPTION);

			if (!is_array($result) || !isset($result['time'], $result['url']) || $result['url'] !== $folder_url) {
				$result = array();
			}

			return array_merge(array('public' => null, 'failed' => false, 'time' => 0, 'url' => $folder_url), $result);
		}

		/**
		 * Checks the folder and saves the result.
		 *
		 * @param string $folder_url The URL of the folder.
		 *
		 * @return array The result, like from {@link get_last_result()}.
		 */
		protected function check($folder_url)
		{
			$result = $this->get_last_result($folder_url);

			// Saved before the check too, so that other pages do not start the same check while it runs.
			// It counts as failed until there is a result.
			$result['time'] = time();
			$result['failed'] = true;
			update_option(self::OPTION, $result, false);

			$is_public = $this->is_public($folder_url);

			// Without an answer the earlier result still counts, otherwise a timeout would hide the warning
			$result['failed'] = $is_public === null;

			if ($is_public !== null) {
				$result['public'] = $is_public;
			}

			update_option(self::OPTION, $result, false);

			return $result;
		}

		/**
		 * Tries to open a file in the folder like a visitor would.
		 *
		 * It is a PDF because servers can treat other file types differently, and it has a new name each time
		 * because a CDN could still have an older one.
		 *
		 * @param string $folder_url The URL of the folder.
		 *
		 * @return bool|null Whether the file could be opened, or null if that is not clear.
		 */
		protected function is_public($folder_url)
		{
			$file_name = 'dhl-access-test-' . strtolower(wp_generate_password(20, false)) . '.pdf';
			$file_path = PR_DHL()->get_dhl_label_folder_dir() . $file_name;
			$content = wp_generate_password(40, false);

			if (!@file_put_contents($file_path, $content)) {
				return null;
			}

			$response = $this->request($folder_url . $file_name);

			@unlink($file_path);

			if (!is_wp_error($response) && strpos(wp_remote_retrieve_body($response), $content) !== false) {
				return true;
			}

			// The folder is only blocked if the server can open other files. Otherwise its requests may be refused in
			// general, for example by a firewall that lets visitors through.
			$response = $this->request(PR_DHL_PLUGIN_DIR_URL . '/assets/css/pr-dhl-admin.css?access-test=' . time());

			if (
				!is_wp_error($response) &&
				(int)wp_remote_retrieve_response_code($response) === 200 &&
				strpos((string)wp_remote_retrieve_header($response, 'content-type'), 'text/css') === 0
			) {
				return false;
			}

			return null;
		}

		/**
		 * @param string $url The URL of a file on this site.
		 *
		 * @return array|WP_Error The response.
		 */
		protected function request($url)
		{
			return wp_remote_get($url, array(
				'timeout' => 5,
				// A certificate that the server itself does not trust says nothing about the access
				'sslverify' => apply_filters('https_local_ssl_verify', false),
			));
		}
	}

endif;
