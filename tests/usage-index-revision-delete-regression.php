<?php
/**
 * Focused regression test: deleting a revision must not clear its parent's usage data.
 *
 * WordPress redirects post-meta writes on a revision to the revision's parent,
 * so the stubs below mirror that behaviour in delete_post_meta().
 *
 * Run: php tests/usage-index-revision-delete-regression.php
 */

define('ABSPATH', __DIR__ . '/');

$GLOBALS['mrn_test_actions'] = array();
$GLOBALS['mrn_test_options'] = array('mrn_media_usage_db_version' => '1');

/*
 * Posts: 100 is a live page, 201 one of its revisions, 202 its autosave,
 * 300 a second page that gets trashed.
 */
$GLOBALS['mrn_test_posts'] = array(
	100 => array('post_type' => 'page', 'post_parent' => 0, 'post_name' => 'about'),
	201 => array('post_type' => 'revision', 'post_parent' => 100, 'post_name' => '100-revision-v1'),
	202 => array('post_type' => 'revision', 'post_parent' => 100, 'post_name' => '100-autosave-v1'),
	300 => array('post_type' => 'page', 'post_parent' => 0, 'post_name' => 'contact'),
);

function mrn_test_reset_state() {
	$GLOBALS['mrn_test_meta'] = array(
		100 => array('_mrn_media_usage_attachment_ids' => array(11, 12)),
		300 => array('_mrn_media_usage_attachment_ids' => array(13)),
	);

	$GLOBALS['wpdb']->rows = array(
		array('attachment_id' => 11, 'source_post_id' => 100),
		array('attachment_id' => 12, 'source_post_id' => 100),
		array('attachment_id' => 13, 'source_post_id' => 300),
	);
}

final class MRN_Test_WPDB {
	public $prefix = 'wp_';
	public $rows = array();

	public function delete($table, $where, $format = null) {
		unset($format);

		if ('wp_mrn_media_usage' !== $table) {
			return 0;
		}

		$before = count($this->rows);
		$this->rows = array_values(
			array_filter(
				$this->rows,
				function ($row) use ($where) {
					return (int) $row['source_post_id'] !== (int) $where['source_post_id'];
				}
			)
		);

		return $before - count($this->rows);
	}
}

$GLOBALS['wpdb'] = new MRN_Test_WPDB();

function add_action($hook_name, $callback, $priority = 10, $accepted_args = 1) {
	$GLOBALS['mrn_test_actions'][$hook_name][] = array($callback, $priority, $accepted_args);
}

function add_filter($hook_name, $callback, $priority = 10, $accepted_args = 1) {
	add_action($hook_name, $callback, $priority, $accepted_args);
}

function do_action($hook_name, $arg) {
	foreach ($GLOBALS['mrn_test_actions'][$hook_name] ?? array() as $registered) {
		call_user_func($registered[0], $arg);
	}
}

function absint($value) {
	return abs((int) $value);
}

function get_option($name, $default_value = false) {
	return $GLOBALS['mrn_test_options'][$name] ?? $default_value;
}

function wp_is_post_revision($post_id) {
	$post = $GLOBALS['mrn_test_posts'][(int) $post_id] ?? null;

	if (!$post || 'revision' !== $post['post_type']) {
		return false;
	}

	return (int) $post['post_parent'];
}

function delete_post_meta($post_id, $meta_key) {
	// Same redirect WordPress core applies in delete_post_meta().
	$parent_id = wp_is_post_revision($post_id);
	if ($parent_id) {
		$post_id = $parent_id;
	}

	if (!isset($GLOBALS['mrn_test_meta'][$post_id][$meta_key])) {
		return false;
	}

	unset($GLOBALS['mrn_test_meta'][$post_id][$meta_key]);
	return true;
}

function mrn_test_has_key($post_id) {
	return isset($GLOBALS['mrn_test_meta'][$post_id]['_mrn_media_usage_attachment_ids']);
}

function mrn_test_row_count($post_id) {
	return count(
		array_filter(
			$GLOBALS['wpdb']->rows,
			function ($row) use ($post_id) {
				return (int) $row['source_post_id'] === (int) $post_id;
			}
		)
	);
}

function mrn_test_assert($condition, $message) {
	if (!$condition) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
}

require_once dirname(__DIR__) . '/includes/class-mrn-media-usage-index.php';

MRN_Media_Usage_Index::init();

mrn_test_assert(isset($GLOBALS['mrn_test_actions']['before_delete_post']), 'before_delete_post cleanup hook is missing.');
mrn_test_assert(isset($GLOBALS['mrn_test_actions']['trashed_post']), 'trashed_post cleanup hook is missing.');

// Pruning a revision (wp_delete_post_revision -> wp_delete_post) fires before_delete_post.
mrn_test_reset_state();
do_action('before_delete_post', 201);
mrn_test_assert(mrn_test_has_key(100), 'Deleting a revision removed the parent page usage key.');
mrn_test_assert(2 === mrn_test_row_count(100), 'Deleting a revision removed the parent page index rows.');
mrn_test_assert(mrn_test_has_key(300) && 1 === mrn_test_row_count(300), 'Deleting a revision touched an unrelated page.');

// Deleting an autosave must behave the same way.
do_action('before_delete_post', 202);
mrn_test_assert(mrn_test_has_key(100), 'Deleting an autosave removed the parent page usage key.');
mrn_test_assert(2 === mrn_test_row_count(100), 'Deleting an autosave removed the parent page index rows.');

// Permanently deleting the real page still clears its key and rows.
do_action('before_delete_post', 100);
mrn_test_assert(!mrn_test_has_key(100), 'Deleting the page left its usage key behind.');
mrn_test_assert(0 === mrn_test_row_count(100), 'Deleting the page left its index rows behind.');
mrn_test_assert(mrn_test_has_key(300) && 1 === mrn_test_row_count(300), 'Deleting one page touched another page.');

// Trashing a real page still clears its key and rows.
mrn_test_reset_state();
do_action('trashed_post', 300);
mrn_test_assert(!mrn_test_has_key(300), 'Trashing the page left its usage key behind.');
mrn_test_assert(0 === mrn_test_row_count(300), 'Trashing the page left its index rows behind.');
mrn_test_assert(mrn_test_has_key(100) && 2 === mrn_test_row_count(100), 'Trashing one page touched another page.');

fwrite(STDOUT, "PASS: Revision deletes keep the parent's usage data; real deletes and trashes still clear it.\n");
