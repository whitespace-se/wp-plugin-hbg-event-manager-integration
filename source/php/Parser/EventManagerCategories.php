<?php
/**
 * Synchronize Event Manager categories with the local event taxonomy.
 */

namespace EventManagerIntegration\Parser;

class EventManagerCategories extends \EventManagerIntegration\Parser
{
    const SOURCE_ID_META = '_event_manager_category_id';
    const TAXONOMY = 'event_categories';

    private $categories = array();
    private $successful = false;

    public function start()
    {
        $categories = $this->fetchCategories();

        if (is_wp_error($categories)) {
            return;
        }

        $terms = get_terms(
            array(
                'taxonomy' => self::TAXONOMY,
                'hide_empty' => false,
                'lang' => '',
            )
        );

        if (is_wp_error($terms)) {
            return;
        }

        $unusedTermIds = $this->getUnusedTermIds($terms);
        if (is_wp_error($unusedTermIds)) {
            return;
        }

        $sourceIds = array();
        foreach ($categories as $category) {
            if (
                !isset($category['id'], $category['name'], $category['slug'])
                || (int)$category['id'] < 1
                || !is_string($category['name'])
                || $category['name'] === ''
                || !is_string($category['slug'])
                || $category['slug'] === ''
                || in_array((int)$category['id'], $sourceIds, true)
            ) {
                return;
            }

            $sourceIds[] = (int)$category['id'];
        }

        foreach ($categories as $category) {
            $parentSourceId = isset($category['parent']) ? (int)$category['parent'] : 0;
            if ($parentSourceId !== 0 && !in_array($parentSourceId, $sourceIds, true)) {
                return;
            }
        }

        $managedTerms = array();
        foreach ($terms as $term) {
            $sourceId = get_term_meta($term->term_id, self::SOURCE_ID_META, true);
            if ($sourceId !== '') {
                $managedTerms[(int)$sourceId] = $term;
            }
        }

        $sourceSlugs = array_column($categories, 'slug');
        $termIds = array();
        $claimedTermIds = array();
        foreach ($categories as $category) {
            $sourceId = (int)$category['id'];
            $term = $managedTerms[$sourceId] ?? $this->findExistingTerm(
                $category,
                $terms,
                $sourceIds,
                $sourceSlugs,
                $claimedTermIds
            );
            $termData = array(
                'description' => $category['description'] ?? '',
                'name' => $category['name'],
                'slug' => $category['slug'],
            );

            if ($term) {
                $result = wp_update_term($term->term_id, self::TAXONOMY, $termData);
            } else {
                $result = wp_insert_term($category['name'], self::TAXONOMY, $termData);
            }

            if (is_wp_error($result) || empty($result['term_id'])) {
                return;
            }

            $termId = (int)$result['term_id'];
            update_term_meta($termId, self::SOURCE_ID_META, $sourceId);
            if ((int)get_term_meta($termId, self::SOURCE_ID_META, true) !== $sourceId) {
                return;
            }
            $termIds[$sourceId] = $termId;
            $claimedTermIds[] = $termId;
        }

        foreach ($categories as $category) {
            $sourceId = (int)$category['id'];
            $parentSourceId = isset($category['parent']) ? (int)$category['parent'] : 0;
            $parentTermId = $termIds[$parentSourceId] ?? 0;
            $result = wp_update_term(
                $termIds[$sourceId],
                self::TAXONOMY,
                array('parent' => $parentTermId)
            );

            if (is_wp_error($result)) {
                return;
            }
        }

        foreach ($terms as $term) {
            $termId = (int)$term->term_id;
            if (!in_array($termId, $claimedTermIds, true) && in_array($termId, $unusedTermIds, true)) {
                $result = wp_delete_term($term->term_id, self::TAXONOMY);
                if (is_wp_error($result) || $result === false) {
                    return;
                }
            }
        }

        $this->categories = $categories;
        $this->successful = true;
    }

    public function getCategories()
    {
        return $this->categories;
    }

    public function isSuccessful()
    {
        return $this->successful;
    }

    private function fetchCategories()
    {
        $categories = array();
        $page = 1;
        $expectedTotal = null;
        $expectedTotalPages = null;

        do {
            $url = add_query_arg(
                array(
                    'hide_empty' => 'false',
                    'page' => $page,
                    'per_page' => 100,
                ),
                untrailingslashit($this->url) . '/event_categories'
            );
            $request = wp_remote_get(
                $url,
                array(
                    'timeout' => 120,
                    'sslverify' => defined('DEV_MODE') && DEV_MODE === true ? false : true,
                    'headers' => array(
                        'ClientSolution' => 'WordPress Integration ' . EVENTMANAGERINTEGRATION_ID,
                        'PhpVersion' => phpversion(),
                        'referrer' => get_home_url(),
                    ),
                )
            );

            if (is_wp_error($request) || wp_remote_retrieve_response_code($request) !== 200) {
                return new \WP_Error('error', __('Category API request failed.', 'event-integration'));
            }

            $pageCategories = json_decode(wp_remote_retrieve_body($request), true);
            if (!is_array($pageCategories)) {
                return new \WP_Error('error', __('Category API response was invalid.', 'event-integration'));
            }

            $totalPagesHeader = wp_remote_retrieve_header($request, 'x-wp-totalpages');
            $totalHeader = wp_remote_retrieve_header($request, 'x-wp-total');
            if (
                !ctype_digit((string)$totalPagesHeader)
                || !ctype_digit((string)$totalHeader)
            ) {
                return new \WP_Error('error', __('Category API pagination was invalid.', 'event-integration'));
            }

            $totalPages = (int)$totalPagesHeader;
            $total = (int)$totalHeader;
            if ($expectedTotal === null) {
                $expectedTotal = $total;
                $expectedTotalPages = $totalPages;
            } elseif ($total !== $expectedTotal || $totalPages !== $expectedTotalPages) {
                return new \WP_Error('error', __('Category API pagination was invalid.', 'event-integration'));
            }

            if (
                ($expectedTotal === 0 && $expectedTotalPages !== 0)
                || ($expectedTotal > 0 && $expectedTotalPages !== (int)ceil($expectedTotal / 100))
            ) {
                return new \WP_Error('error', __('Category API pagination was invalid.', 'event-integration'));
            }

            if ($expectedTotalPages > 0) {
                $expectedPageSize = $page < $expectedTotalPages
                    ? 100
                    : $expectedTotal - (($expectedTotalPages - 1) * 100);
                if (count($pageCategories) !== $expectedPageSize) {
                    return new \WP_Error('error', __('Category API response was incomplete.', 'event-integration'));
                }
            }

            $categories = array_merge($categories, $pageCategories);
            $page++;
        } while ($page <= $expectedTotalPages);

        if (count($categories) !== $expectedTotal) {
            return new \WP_Error('error', __('Category API response was incomplete.', 'event-integration'));
        }

        return $categories;
    }

    private function findExistingTerm($category, $terms, $sourceIds, $sourceSlugs, $claimedTermIds)
    {
        $nameMatches = array();
        foreach ($terms as $term) {
            if (in_array((int)$term->term_id, $claimedTermIds, true)) {
                continue;
            }

            $managedSourceId = get_term_meta($term->term_id, self::SOURCE_ID_META, true);
            if ($managedSourceId !== '' && in_array((int)$managedSourceId, $sourceIds, true)) {
                continue;
            }

            if ($term->slug === $category['slug']) {
                return $term;
            }

            // Reserve exact slug matches across the complete source list so
            // name fallback cannot change a saved module's category identity.
            if (in_array($term->slug, $sourceSlugs, true)) {
                continue;
            }

            if (strcasecmp($term->name, $category['name']) === 0) {
                $nameMatches[] = $term;
            }
        }

        return count($nameMatches) === 1 ? $nameMatches[0] : false;
    }

    private function getUnusedTermIds($terms)
    {
        $referencedTermIds = array();
        $moduleIds = get_posts(
            array(
                'fields' => 'ids',
                'meta_key' => 'mod_event_categories_list',
                'nopaging' => true,
                'post_status' => get_post_stati(),
                'post_type' => 'mod-event',
                'suppress_filters' => true,
            )
        );

        if (!is_array($moduleIds)) {
            return new \WP_Error('error', __('Event module categories could not be read.', 'event-integration'));
        }

        foreach ($moduleIds as $moduleId) {
            $categoryIds = get_post_meta($moduleId, 'mod_event_categories_list', true);
            $categoryIds = is_array($categoryIds) ? $categoryIds : array($categoryIds);
            foreach ($categoryIds as $categoryId) {
                if ((int)$categoryId > 0) {
                    $referencedTermIds[] = (int)$categoryId;
                }
            }
        }

        $unusedTermIds = array();
        foreach ($terms as $term) {
            $termId = (int)$term->term_id;
            if (in_array($termId, $referencedTermIds, true)) {
                continue;
            }

            $objectIds = get_objects_in_term($termId, self::TAXONOMY);
            if (is_wp_error($objectIds)) {
                return $objectIds;
            }

            if (empty($objectIds)) {
                $unusedTermIds[] = $termId;
            }
        }

        return $unusedTermIds;
    }
}
