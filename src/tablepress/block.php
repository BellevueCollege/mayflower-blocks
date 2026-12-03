<?php
// if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Get table data from WP options and match the tables against passed attributes
function mbg4_tablepress_callback( $attributes ) {
	if ( isset( $attributes['postId'] ) || isset( $attributes['tableId'] ) ) {
		$tablepress_options     = json_decode( get_option( 'tablepress_tables' ) );
		$tablepress_table_posts = $tablepress_options->table_post;
		$tables_array           = get_object_vars( $tablepress_table_posts );

		if ( 'select' !== $attributes['postId'] ) {
				$table_id = array_search( $attributes['postId'], $tables_array );
				return do_shortcode( '[table id=' .  $table_id . '/]' );
		} elseif ( isset( $attributes['tableId'] ) ) {
			return do_shortcode( '[table id=' . $attributes['tableId'] . '/]' );
		}
	}
}

/**
 * Add REST API support to TablePress to query through all tables in editor
 */
add_filter( 'register_post_type_args', 'register_tablepress_table', 10, 2 );

function register_tablepress_table( $args, $post_type ) {
	if ( 'tablepress_table' === $post_type ) {
		$args['show_in_rest']          = true;
		$args['rest_controller_class'] = 'MBG4_TablePress_Table_REST_Controller';
	}
	return $args;
}

/**
 * REST controller for TablePress tables.
 *
 * TablePress stores every table as a published post whose content holds all cell data,
 * including hidden rows. The default posts controller lets anyone read published posts,
 * so this controller limits reads to users who can edit posts or TablePress tables.
 */
class MBG4_TablePress_Table_REST_Controller extends WP_REST_Posts_Controller {

	/**
	 * Checks if the current user may list tables.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error True if the request has read access, WP_Error object otherwise.
	 */
	public function get_items_permissions_check( $request ) {
		if ( ! $this->current_user_can_read_tables() ) {
			return $this->get_forbidden_error();
		}
		return parent::get_items_permissions_check( $request );
	}

	/**
	 * Checks if the current user may read a single table.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error True if the request has read access, WP_Error object otherwise.
	 */
	public function get_item_permissions_check( $request ) {
		if ( ! $this->current_user_can_read_tables() ) {
			return $this->get_forbidden_error();
		}
		return parent::get_item_permissions_check( $request );
	}

	/**
	 * Checks if the current user may read a given table post.
	 *
	 * Also used when filtering collection results and embedding linked posts.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool Whether the post can be read.
	 */
	public function check_read_permission( $post ) {
		return $this->current_user_can_read_tables() && parent::check_read_permission( $post );
	}

	/**
	 * Checks if the current user may read any table.
	 *
	 * @return bool Whether the current user can edit posts or TablePress tables.
	 */
	private function current_user_can_read_tables() {
		return current_user_can( 'edit_posts' ) || current_user_can( 'tablepress_edit_tables' );
	}

	/**
	 * Builds the error returned when table reads are not allowed.
	 *
	 * @return WP_Error Error with a 401 status for logged-out users and 403 otherwise.
	 */
	private function get_forbidden_error() {
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view TablePress tables.', 'mayflower-blocks' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}
}

