<?php
/**
 * Plugin Name: Duplicate Taxonomy Terms
 * Description: Adds "Duplicate" row action and bulk action to clone taxonomy terms, including term meta (ACF, WooCommerce term thumbnail, etc).
 * Author: Galexia
 * Version: 1.0.0
 */

// ===== Utilities =====

/**
 * Duplicate a term (and its meta) into the same taxonomy.
 *
 * @param int    $term_id
 * @param string $taxonomy
 * @param array  $overrides Optional wp_insert_term() args to override (description, parent, slug, etc).
 * @return int|\WP_Error New term ID or error
 */
function dt_duplicate_term( int $term_id, string $taxonomy, array $overrides = [] ) {
    $orig = get_term( $term_id, $taxonomy );
    if ( ! $orig || is_wp_error( $orig ) ) {
        return new \WP_Error( 'dt_invalid_term', __( 'Original term not found.', 'dt' ) );
    }

    $tax_obj = get_taxonomy( $taxonomy );
    if ( ! $tax_obj || ! current_user_can( $tax_obj->cap->manage_terms ) ) {
        return new \WP_Error( 'dt_no_caps', __( 'You do not have permission to duplicate this term.', 'dt' ) );
    }

    // Name: append “ (Copy)”. Allow filtering.
    $new_name = apply_filters( 'dt_duplicate_term_name', sprintf( '%s (Copy)', $orig->name ), $orig );

    // Build args. Let WP generate a unique slug; don’t set 'slug' unless you want to control it.
    $args = array_merge(
        [
            'description' => $orig->description,
            'parent'      => (int) $orig->parent,
            'term_group'  => (int) $orig->term_group,
        ],
        $overrides
    );

    $insert = wp_insert_term( $new_name, $taxonomy, $args );
    if ( is_wp_error( $insert ) ) {
        return $insert;
    }

    $new_term_id = (int) $insert['term_id'];

    // Copy all term meta, but if ACF is active we let ACF handle its own
    // field keys (including flexible content/repeaters) via update_field().
    $all_meta = get_term_meta( $term_id );
    $acf_active = function_exists( 'get_field_objects' ) && function_exists( 'update_field' );

    // Build a set of meta keys managed by ACF by checking for their reference
    // meta (the underscore-prefixed key with value like 'field_XXXX').
    $acf_meta_keys = [];
    if ( $acf_active && is_array( $all_meta ) ) {
        foreach ( $all_meta as $meta_key => $values ) {
            $ref_key = '_' . ltrim( $meta_key, '_' );
            if ( isset( $all_meta[ $ref_key ] ) ) {
                // Reference values are arrays; check any value begins with 'field_'.
                foreach ( (array) $all_meta[ $ref_key ] as $ref_val ) {
                    if ( is_string( $ref_val ) && str_starts_with( $ref_val, 'field_' ) ) {
                        $acf_meta_keys[ $meta_key ] = true;
                        $acf_meta_keys[ $ref_key ]  = true; // skip the reference as well
                        break;
                    }
                }
            }
        }
    }

    // Raw copy for non-ACF meta keys.
    if ( is_array( $all_meta ) ) {
        foreach ( $all_meta as $key => $values ) {
            if ( $acf_active && isset( $acf_meta_keys[ $key ] ) ) {
                continue; // skip ACF-managed meta; ACF API will recreate
            }
            // Allow external code to skip certain keys.
            if ( apply_filters( 'dt_skip_meta_key', false, $key, $orig, $taxonomy ) ) {
                continue;
            }
            foreach ( (array) $values as $value ) {
                add_term_meta( $new_term_id, $key, $value );
            }
        }
    }

    // Use ACF to copy ACF-managed fields correctly (handles flexible content, etc.).
    if ( $acf_active ) {
        $acf_objects = get_field_objects( 'term_' . $term_id );
        if ( is_array( $acf_objects ) ) {
            foreach ( $acf_objects as $field ) {
                if ( isset( $field['key'] ) ) {
                    // Use field key to avoid name collisions and ensure integrity.
                    update_field( $field['key'], $field['value'], 'term_' . $new_term_id );
                }
            }
        }
    }

    do_action( 'dt_term_duplicated', $new_term_id, $orig, $taxonomy );
    return $new_term_id;
}

// ===== Single row action ("Duplicate") =====

add_filter( 'tag_row_actions', function( array $actions, $term ) {
    if ( empty( $term->term_id ) || empty( $term->taxonomy ) ) {
        return $actions;
    }

    $tax_obj = get_taxonomy( $term->taxonomy );
    if ( ! $tax_obj || ! current_user_can( $tax_obj->cap->manage_terms ) ) {
        return $actions;
    }

    $url = wp_nonce_url(
        add_query_arg(
            [
                'action'   => 'dt_duplicate_term',
                'term_id'  => (int) $term->term_id,
                'taxonomy' => $term->taxonomy,
            ],
            admin_url( 'admin.php' )
        ),
        'dt_duplicate_term_' . (int) $term->term_id
    );

    $actions['dt_duplicate'] = sprintf(
        '<a href="%s">%s</a>',
        esc_url( $url ),
        esc_html__( 'Duplicate', 'dt' )
    );

    return $actions;
}, 10, 2 );

// Handle the single duplicate action.
add_action( 'admin_action_dt_duplicate_term', function() {
    $term_id  = isset( $_GET['term_id'] ) ? (int) $_GET['term_id'] : 0;
    $taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( $_GET['taxonomy'] ) : '';

    if ( ! $term_id || ! $taxonomy ) {
        wp_die( esc_html__( 'Invalid request.', 'dt' ) );
    }

    check_admin_referer( 'dt_duplicate_term_' . $term_id );

    $result = dt_duplicate_term( $term_id, $taxonomy );

    $redirect = wp_get_referer();
    if ( ! $redirect ) {
        $redirect = admin_url( 'edit-tags.php?taxonomy=' . urlencode( $taxonomy ) );
    }

    if ( is_wp_error( $result ) ) {
        $redirect = add_query_arg(
            [
                'dt_error' => rawurlencode( $result->get_error_message() ),
            ],
            $redirect
        );
    } else {
        $redirect = add_query_arg(
            [
                'dt_duplicated' => 1,
                'dt_new'        => (int) $result,
            ],
            $redirect
        );
    }

    wp_safe_redirect( $redirect );
    exit;
} );

// ===== Bulk action ("Duplicate") =====

add_action( 'admin_init', function() {
    // Register bulk action for every registered taxonomy terms screen.
    foreach ( get_taxonomies( [], 'names' ) as $tax ) {
        add_filter( "bulk_actions-edit-{$tax}", function( $bulk_actions ) {
            $bulk_actions['dt_bulk_duplicate'] = __( 'Duplicate', 'dt' );
            return $bulk_actions;
        } );

        add_filter( "handle_bulk_actions-edit-{$tax}", function( $redirect_to, $doaction, $term_ids ) use ( $tax ) {
            if ( 'dt_bulk_duplicate' !== $doaction ) {
                return $redirect_to;
            }
            $count = 0;
            foreach ( (array) $term_ids as $tid ) {
                $res = dt_duplicate_term( (int) $tid, $tax );
                if ( ! is_wp_error( $res ) ) {
                    $count++;
                }
            }
            $redirect_to = add_query_arg(
                [
                    'dt_bulk_duplicated' => (int) $count,
                ],
                $redirect_to
            );
            return $redirect_to;
        }, 10, 3 );
    }
} );

// ===== Admin notices =====

add_action( 'admin_notices', function() {
    if ( isset( $_GET['dt_duplicated'] ) ) {
        echo '<div class="notice notice-success is-dismissible"><p>' .
             esc_html__( 'Term duplicated.', 'dt' ) . '</p></div>';
    }
    if ( isset( $_GET['dt_bulk_duplicated'] ) ) {
        $n = (int) $_GET['dt_bulk_duplicated'];
        printf(
            '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
            esc_html( sprintf( _n( '%d term duplicated.', '%d terms duplicated.', $n, 'dt' ), $n ) )
        );
    }
    if ( isset( $_GET['dt_error'] ) ) {
        echo '<div class="notice notice-error is-dismissible"><p>' .
             esc_html( wp_unslash( $_GET['dt_error'] ) ) . '</p></div>';
    }
} );
