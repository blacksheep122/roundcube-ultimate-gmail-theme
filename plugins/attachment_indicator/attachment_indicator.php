<?php

/**
 * Accurate attachment indicators for the message list.
 *
 * Roundcube normally shows the paperclip from the top-level Content-Type alone,
 * so multipart/mixed messages without any file parts can look as if they had
 * attachments. This plugin asks IMAP for BODYSTRUCTURE together with the list
 * headers and corrects the flags before rows are rendered.
 *
 * @license GNU GPLv3+
 */
class attachment_indicator extends rcube_plugin
{
    /** @var string */
    public $task = 'mail';

    /**
     * Plugin initialization.
     */
    #[\Override]
    public function init()
    {
        $this->add_hook('storage_init', [$this, 'storage_init']);
        $this->add_hook('messages_list', [$this, 'messages_list']);
    }

    /**
     * Fetch BODYSTRUCTURE in the same IMAP FETCH command as message-list headers.
     *
     * @param array $options Storage options
     *
     * @return array
     */
    public function storage_init($options)
    {
        $items = (array) ($options['fetch_items'] ?? []);

        if (!in_array('BODYSTRUCTURE', $items, true)) {
            $items[] = 'BODYSTRUCTURE';
        }

        $options['fetch_items'] = $items;

        return $options;
    }

    /**
     * Correct hasattachment/hasnoattachment flags for rows being rendered.
     *
     * @param array $args Hook arguments
     *
     * @return array
     */
    public function messages_list($args)
    {
        foreach ((array) ($args['messages'] ?? []) as $header) {
            if (!is_object($header) || empty($header->ctype) || !$this->needs_inspection($header)) {
                continue;
            }

            $has_attachment = $this->inspect_message($header);

            // Fail open: without structure data keep Roundcube's original heuristic.
            if ($has_attachment !== null) {
                $this->set_attachment_flags($header, $has_attachment);
            }
        }

        return $args;
    }

    /**
     * Only types used by Roundcube's paperclip heuristic need correction.
     *
     * @param rcube_message_header $header Message header
     */
    private function needs_inspection($header): bool
    {
        $ctype = strtolower((string) $header->ctype);

        return str_starts_with($ctype, 'multipart/')
            || str_starts_with($ctype, 'application/');
    }

    /**
     * Inspect the already-fetched BODYSTRUCTURE, falling back to Roundcube's
     * message-structure loader for rows read from an older message cache.
     *
     * @param rcube_message_header $header Message header
     *
     * @return bool|null Null when no structure is available
     */
    private function inspect_message($header): ?bool
    {
        if (!empty($header->structure)) {
            return self::object_structure_has_attachment($header->structure);
        }

        if (!empty($header->bodystructure) && is_array($header->bodystructure)) {
            return self::bodystructure_has_attachment($header->bodystructure);
        }

        if (empty($header->uid)) {
            return null;
        }

        $storage = rcmail::get_instance()->get_storage();
        $message = $storage->get_message($header->uid, $header->folder);

        if (empty($message) || empty($message->structure)) {
            return null;
        }

        return self::object_structure_has_attachment($message->structure);
    }

    /**
     * Store the corrected state in both places used by current and older Roundcube code.
     *
     * @param rcube_message_header $header        Message header
     * @param bool                 $has_attachment Whether a file-like part exists
     */
    private function set_attachment_flags($header, bool $has_attachment): void
    {
        $header->flags['HASATTACHMENT'] = $has_attachment;
        $header->flags['HASNOATTACHMENT'] = !$has_attachment;

        if (!is_array($header->list_flags)) {
            $header->list_flags = [];
        }

        $header->list_flags['hasattachment'] = $has_attachment ? 1 : 0;
        $header->list_flags['hasnoattachment'] = $has_attachment ? 0 : 1;
    }

    /**
     * Detect file-like leaf parts in a raw IMAP BODYSTRUCTURE response.
     *
     * This intentionally follows the practical cases Roundcube itself treats as
     * attachments: explicit attachment disposition, a filename/name parameter,
     * calendar parts, TNEF containers, embedded messages and non-text parts in
     * multipart/mixed or multipart/alternative containers.
     *
     * @param array $structure IMAP BODYSTRUCTURE array
     */
    public static function bodystructure_has_attachment(array $structure): bool
    {
        return self::raw_part_has_attachment($structure);
    }

    /**
     * Recursive raw BODYSTRUCTURE inspector.
     *
     * @param array  $part        MIME part structure
     * @param string $parent_type Parent MIME type
     */
    private static function raw_part_has_attachment(array $part, string $parent_type = ''): bool
    {
        if (!array_key_exists(0, $part)) {
            return false;
        }

        // Multipart parts start with their child parts; the first string after
        // them is the multipart subtype (RFC 3501 BODYSTRUCTURE).
        if (is_array($part[0])) {
            $subtype = 'mixed';

            for ($i = 1, $count = count($part); $i < $count; $i++) {
                if (is_string($part[$i])) {
                    $subtype = strtolower($part[$i]);
                    break;
                }
            }

            $type = 'multipart/' . $subtype;

            for ($i = 0, $count = count($part); $i < $count; $i++) {
                if (!is_array($part[$i])) {
                    break;
                }

                if (self::raw_part_has_attachment($part[$i], $type)) {
                    return true;
                }
            }

            return false;
        }

        $primary = isset($part[0]) && is_string($part[0]) ? strtolower($part[0]) : 'text';
        $secondary = isset($part[1]) && is_string($part[1]) ? strtolower($part[1]) : 'plain';
        $type = $primary . '/' . $secondary;

        if ($type === 'message/rfc822') {
            return true;
        }

        $params_index = is_array($part[1] ?? null) ? 1 : 2;
        $params = self::read_parameters($part[$params_index] ?? null);
        [$disposition, $disposition_params] = self::read_disposition($part, $primary, $type);

        if ($disposition === 'attachment') {
            return true;
        }

        // Explicit inline parts are embedded body content (e.g. cid: images in
        // HTML mail), even when they carry a name/filename parameter.
        if ($disposition === 'inline') {
            return false;
        }

        // Parts with a Content-ID inside multipart/related are embedded
        // resources referenced by the HTML body, not file attachments.
        if (
            $parent_type === 'multipart/related'
            && isset($part[3]) && is_string($part[3]) && $part[3] !== ''
        ) {
            return false;
        }

        if (self::has_name_parameter($params) || self::has_name_parameter($disposition_params)) {
            return true;
        }

        if ($type === 'text/calendar') {
            return true;
        }

        if ($primary === 'application' && str_contains($secondary, 'ms-tnef')) {
            return true;
        }

        // In mixed and alternative containers a non-text leaf is not message
        // body content. This also covers attachments missing Content-Disposition.
        if (
            in_array($parent_type, ['multipart/mixed', 'multipart/alternative'], true)
            && !in_array($primary, ['text', 'multipart'], true)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Read a MIME parameter continuation list as lower-case key/value pairs.
     *
     * @param mixed $params BODYSTRUCTURE parameter list
     */
    private static function read_parameters($params): array
    {
        $result = [];

        if (!is_array($params)) {
            return $result;
        }

        for ($i = 0, $count = count($params); $i + 1 < $count; $i += 2) {
            if (is_string($params[$i]) && (is_string($params[$i + 1]) || is_numeric($params[$i + 1]))) {
                $result[strtolower($params[$i])] = (string) $params[$i + 1];
            }
        }

        return $result;
    }

    /**
     * Read Content-Disposition data from its RFC-defined BODYSTRUCTURE position.
     *
     * @param array  $part    MIME part structure
     * @param string $primary Primary MIME type
     * @param string $type    Full MIME type
     *
     * @return array{0:string,1:array}
     */
    private static function read_disposition(array $part, string $primary, string $type): array
    {
        $index = 8;

        if ($primary === 'text') {
            $index++;
        } elseif ($type === 'message/rfc822') {
            $index += 3;
        }

        $disposition = $part[$index] ?? null;

        if (!is_array($disposition) || count($disposition) !== 2 || !is_string($disposition[0])) {
            return ['', []];
        }

        return [strtolower($disposition[0]), self::read_parameters($disposition[1])];
    }

    /**
     * Whether parameters contain a filename/name, including RFC 2231 variants.
     */
    private static function has_name_parameter(array $params): bool
    {
        foreach (array_keys($params) as $name) {
            if (preg_match('/^(name|filename)(\*|$)/', $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inspector for Roundcube's normalized rcube_message_part tree, used only
     * when a cached row did not contain the raw BODYSTRUCTURE.
     *
     * @param rcube_message_part $part        MIME part
     * @param string             $parent_type Parent MIME type
     */
    private static function object_structure_has_attachment($part, string $parent_type = ''): bool
    {
        $type = strtolower((string) ($part->mimetype ?? ''));
        $primary = strtolower((string) ($part->ctype_primary ?? ''));

        if ($type === 'message/rfc822') {
            return true;
        }

        if (!empty($part->parts) && is_array($part->parts)) {
            foreach ($part->parts as $child) {
                if (self::object_structure_has_attachment($child, $type)) {
                    return true;
                }
            }

            return false;
        }

        if (($part->disposition ?? '') === 'attachment') {
            return true;
        }

        // Inline parts are embedded body content, not file attachments.
        if (($part->disposition ?? '') === 'inline') {
            return false;
        }

        // Content-ID parts in multipart/related are embedded resources.
        if ($parent_type === 'multipart/related' && !empty($part->content_id)) {
            return false;
        }

        if (!empty($part->filename)) {
            return true;
        }

        if ($type === 'text/calendar') {
            return true;
        }

        if ($primary === 'application' && str_contains((string) ($part->ctype_secondary ?? ''), 'ms-tnef')) {
            return true;
        }

        return in_array($parent_type, ['multipart/mixed', 'multipart/alternative'], true)
            && !in_array($primary, ['text', 'multipart'], true);
    }
}
