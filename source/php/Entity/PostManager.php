<?php

namespace EventManagerIntegration\Entity;

use EventManagerIntegration\Helper\HelperService;
use EventManagerIntegration\Helper\ImportedImage;
use WP_Error;

abstract class PostManager
{
    /**
     * Post object sticky values
     */
    public $post_type = null;
    public $post_status = 'publish';
    public $ID; 

    /**
     * Keys that counts as post object properties
     * Any other key will be treated as meta properties
     * @var array
     */
    public $allowedPostFields = array(
        'ID',
        'post_author',
        'post_date',
        'post_date_gmt',
        'post_content',
        'post_content_filtered',
        'post_title',
        'post_excerpt',
        'post_status',
        'comment_status',
        'ping_status',
        'post_password',
        'post_name',
        'to_ping',
        'pinged',
        'post_modified',
        'post_modified_gmt',
        'post_parent',
        'menu_order',
        'post_mime_type',
        'guid'
    );

    /**
     * Constructor
     * @param array $postData Post object fields as array
     * @param array $metaData Post meta as array
     */
    public function __construct($postData = array(), $metaData = array())
    {
        if (is_null($this->post_type)) {
            throw new \Exception('You need to specify a post type by setting the class property $postType');
            exit;
        }

        // Add post data as separate object parameters
        foreach ($postData as $key => $value) {
            $this->{$key} = $value;
        }

        // Add meta data as separate object parameters
        foreach ($metaData as $key => $value) {
            $this->{$key} = $value;
        }
    }

    /**
     * Get  posts
     * @param  integer      $count      Number of posts to get
     * @param  array        $metaQuery  Meta query
     * @param  string       $postType   Post type
     * @param  array|string $postStatus Post status
     * @return array                       Found posts
     */
    public static function get($count, $metaQuery, $postType, $postStatus = array('publish', 'draft'))
    {
        $args = array(
            'posts_per_page' => $count,
            'post_type' => $postType,
            'orderby' => 'date',
            'order' => 'DESC'
        );

        $args['post_status'] = (array)$postStatus;

        if (is_array($metaQuery)) {
            $args['meta_query'] = $metaQuery;
        }

        $posts = get_posts($args);

        if ($count == 1 && isset($posts[0])) {
            $posts = $posts[0];
        }

        return $posts;
    }


    public function filterMeta($meta)
    {
        $meta = array_filter($meta, array($this, 'removeEmpty'));
        return $meta;
    }

    /**
     * Remove all values that are empty, except the value 0
     * @param  $metaValue
     * @return $metaValue
     */
    public function removeEmpty($metaValue)
    {
        if (is_array($metaValue)) {
            return $metaValue;
        }

        return ($metaValue !== null && $metaValue !== false && $metaValue !== '');
    }

    /**
     * Get all values that are empty
     * @param  $metaValue
     * @return $metaValue
     */
    public function getEmptyValues($metaValue)
    {
        if (is_array($metaValue) && empty($metaValue)) {
            return $metaValue;
        }

        return ($metaValue == null || $metaValue == false || $metaValue == '');
    }

    /**
     * Delete meta data from db if it's deleted from API
     * @param  array $meta    empty meta data fields
     * @param  int   $post_id post object id
     * @return void
     */
    public function removeEmptyMeta($meta, $post_id)
    {
        foreach ($meta as $key => $value) {
            $meta = get_post_meta($post_id, $key, true);
            if ($meta) {
                delete_post_meta($post_id, $key);
            }
        }
    }

    /**
     * Saves the event and it's data
     * @return integer The inserted/updated post id
     */
    public function save()
    {
        $this->beforeSave();

        // Arrays for holding save data
        $post = array();
        $meta = array();
        $post['post_status'] = $this->post_status;

        // Get the default class variables and set it's keys to forbiddenKeys
        $defaultData = get_class_vars(get_class($this));
        $forbiddenKeys = array_keys($defaultData);

        $data = array_filter(get_object_vars($this), function ($item) use ($forbiddenKeys) {
            return !in_array($item, $forbiddenKeys);
        }, ARRAY_FILTER_USE_KEY);

        // If data key is allowed post field add to $post else add to $meta
        foreach ($data as $key => $value) {
            if (in_array($key, $this->allowedPostFields)) {
                $post[$key] = $value;
                continue;
            }

            $meta[$key] = $value;
        }

        // Save empty meta to array
        $empty_meta_values = array_filter($meta, array($this, 'getEmptyValues'));

        // Do not include null values in meta
        $meta = array_filter($meta, array($this, 'removeEmpty'));

        $post['post_type'] = $this->post_type;
        $post['meta_input'] = $meta;

        // Check if duplicate by matching "_event_manager_id" meta value
        if (isset($meta['_event_manager_id'])) {
            $duplicate = self::get(
                1,
                array(
                    'relation' => 'AND',
                    array(
                        'key' => '_event_manager_id',
                        'value' => $meta['_event_manager_id'],
                        'compare' => '='
                    )
                ),
                $this->post_type
            );
        }

        // Update if duplicate
        if (isset($duplicate->ID)) {
            $localTime = self::sourceTimestamp(get_post_meta($duplicate->ID, 'last_update', true));
            $remoteTime = self::sourceTimestamp($meta['last_update'] ?? null);

            if ($remoteTime === null || $localTime !== $remoteTime || (isset($meta['occasions_complete']) &&
                $meta['occasions_complete'] !== get_post_meta($duplicate->ID, 'occasions_complete', true))) {
                $post['ID'] = $duplicate->ID;
                $this->ID = wp_update_post($post);
                $isDuplicate = true;
            } else {
                return false;
            }
        } else {
            // Create if not duplicate, and occasions exists
            if (isset($post['meta_input']['occasions_complete']) && !empty($post['meta_input']['occasions_complete'])) {
                $this->ID = wp_insert_post($post, true);
            } else {
                return false;
            }
        }

        // Remove empty meta values from db
        $this->removeEmptyMeta($empty_meta_values, $this->ID);

        return $this->afterSave();
    }

    /** WordPress modified_gmt is UTC when the source omits an offset. */
    private static function sourceTimestamp($value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:?\d{2})?$/D', $value)) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            $errors = \DateTimeImmutable::getLastErrors();
            return !empty($errors['warning_count']) ? null : $date->getTimestamp();
        } catch (\Exception $error) {
            return null;
        }
    }

    /**
     * Uploads an image from a specified url and sets it as the current post's featured image
     * @param $url
     * @param $featured
     * @return bool|object
     */
    public function setFeaturedImageFromUrl($url, $featured, HelperService $helperService)
    {
        if (!isset($this->ID)) {
            return false;
        }

        if (!$this->isUrl($url)) {
            return false;
        }

        $post = get_post($this->ID);
        if (!is_string(get_post_status($this->ID)) || !isset($post->post_name)) {
            return false;
        }

        $response = wp_safe_remote_get($url, ['timeout' => 30]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }
        $imgContent = wp_remote_retrieve_body($response);
        if (!$imgContent) {
            return false;
        }

        $contentHash = ImportedImage::getContentHash($imgContent);
        $existingAttachmentId = $this->findImportedAttachmentByHash($contentHash);
        if ($existingAttachmentId) {
            return $this->bindImageToEvent($existingAttachmentId, $featured);
        }

        $upload = wp_upload_dir();
        if (!empty($upload['error']) || empty($upload['basedir']) || empty($upload['baseurl'])) {
            return false;
        }

        // Upload path
        $relativeUploadDir = 'events/' . date('Y') . '/' . date('m');
        $uploadDir = $upload['basedir'] . '/' . $relativeUploadDir;

        //Create dir
        if (!is_dir($uploadDir) && !wp_mkdir_p($uploadDir)) {
            return new WP_Error('event', __('Could not create folder', 'event-integration') . ' "' . $uploadDir . '", ' . __('please go ahead and create it manually and rerun the import.', 'event-integration'));
        }

        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $filenameTemp = wp_tempnam($post->post_name, $uploadDir);
        $bytesWritten = $filenameTemp ? file_put_contents($filenameTemp, $imgContent) : false;
        if ($bytesWritten === false || $bytesWritten !== strlen($imgContent)) {
            if ($filenameTemp) {
                @unlink($filenameTemp);
            }
            return false;
        }

        $mimeFileType = mime_content_type($filenameTemp);
        $filetype = is_string($mimeFileType)
            ? $helperService->getImageExtensionFromMimeType($mimeFileType)
            : null;
        if (!$filetype) {
            @unlink($filenameTemp);
            return false;
        }

        $slug = sanitize_file_name($post->post_name);
        if ($slug === '') {
            $slug = 'event-' . $this->ID;
        }
        $filename = ImportedImage::getFilename($slug, $contentHash, $filetype);
        $file = $uploadDir . '/' . $filename;

        if (file_exists($file)) {
            if (hash_file('sha256', $file) !== $contentHash) {
                @unlink($filenameTemp);
                return false;
            }
            @unlink($filenameTemp);
        } elseif (!rename($filenameTemp, $file)) {
            @unlink($filenameTemp);
            return false;
        }

        $previousAttachmentId = $featured ? get_post_thumbnail_id($this->ID) : 0;
        $attachmentId = wp_insert_attachment(
            array(
                'guid' => $upload['baseurl'] . '/' . $relativeUploadDir . '/' . $filename,
                'post_mime_type' => $mimeFileType,
                'post_title' => $post->post_name,
                'post_content' => '',
                'post_status' => 'inherit',
                'post_parent' => $this->ID
            ),
            $file,
            $this->ID,
            true
        );

        if (is_wp_error($attachmentId)) {
            @unlink($file);
            return false;
        }

        update_attached_file($attachmentId, $file);
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $metadata = wp_generate_attachment_metadata($attachmentId, $file);
        // Core image generation can persist this exact metadata itself.
        if (empty($metadata['width']) || empty($metadata['height']) ||
            (!wp_update_attachment_metadata($attachmentId, $metadata) &&
                wp_get_attachment_metadata($attachmentId, true) !== $metadata)) {
            wp_delete_attachment($attachmentId, true);
            return false;
        }

        update_post_meta($attachmentId, 'event-manager-media', 1);
        update_post_meta($attachmentId, '_event_manager_media_hash', $contentHash);
        update_post_meta($attachmentId, '_event_manager_media_source', esc_url_raw($url));

        if (!$this->bindImageToEvent($attachmentId, $featured)) {
            wp_delete_attachment($attachmentId, true);
            return false;
        }

        if ($featured && $previousAttachmentId && $previousAttachmentId !== $attachmentId) {
            $this->deleteUnreferencedImportedAttachment($previousAttachmentId);
        }

        return true;
    }

    private function findImportedAttachmentByHash($hash)
    {
        $attachments = get_posts(array(
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_parent' => $this->ID,
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_key' => '_event_manager_media_hash',
            'meta_value' => $hash
        ));

        if (empty($attachments[0])) {
            return 0;
        }

        $file = get_attached_file($attachments[0]);
        return is_string($file) && is_file($file) ? (int) $attachments[0] : 0;
    }

    private function deleteUnreferencedImportedAttachment($attachmentId)
    {
        $attachment = get_post($attachmentId);
        if (!$attachment || (int) $attachment->post_parent !== (int) $this->ID ||
            !get_post_meta($attachmentId, 'event-manager-media', true)) {
            return;
        }

        $references = get_posts(array(
            'post_type' => 'any',
            'post_status' => 'any',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => array(
                'relation' => 'OR',
                array(
                    'key' => '_thumbnail_id',
                    'value' => (string) $attachmentId,
                    'compare' => '='
                ),
                array(
                    'key' => 'event_gallery',
                    'value' => (string) $attachmentId,
                    'compare' => 'LIKE'
                )
            )
        ));

        if (!$references) {
            wp_delete_attachment($attachmentId, true);
        }
    }

    /**
     * Adds the image to the database as a galleryitem or featured image
     * @param $attachmentId
     * @param $featured
     * @return bool|object
     */
    public function bindImageToEvent($attachmentId, $featured = true) {
        // Set image as featured image or add to gallery
        if ($featured) {
            if ((int) get_post_thumbnail_id($this->ID) === (int) $attachmentId) {
                return true;
            }
            return set_post_thumbnail($this->ID, $attachmentId);
        } else {
            $gallery_meta = get_post_meta($this->ID, 'event_gallery', true);
            if (empty($gallery_meta)) {
                return add_post_meta($this->ID, 'event_gallery', array($attachmentId));
            } else {
                if (in_array($attachmentId, $gallery_meta)) {
                    return true;
                }
                $gallery_meta[] = $attachmentId;
                return update_post_meta($this->ID, 'event_gallery', array_unique($gallery_meta));
            }
        }
    }

    /**
     * Validates url
     * @param  string $url Url to validate
     * @return boolean
     */
    private function isUrl($url)
    {

        if (filter_var(remove_accents($url), FILTER_VALIDATE_URL)) {
            return true;
        }

        return false;
    }
}
