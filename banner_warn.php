<?php

    /**
     * Banner Warn
     *
     * Displays warnings to the user under various contexts
     *
     * @license MIT License: <http://opensource.org/licenses/MIT>
     * @author Varun Patil
     * @category  Plugin for RoundCube WebMail
     */
    class banner_warn extends rcube_plugin
    {
        public $task = 'mail';

        private $org_mail_regex;
        private $x_spam_status_header;
        private $x_spam_level_header;
        private $received_spf_header;
        private $spam_level_threshold;
        private $avatar_images;

        function init()
        {
            $this->load_config('config.inc.php.dist');
            $this->load_config('config.inc.php');

            $this->include_script('banner_warn.js');
            $this->include_stylesheet('banner_warn.css');

            $this->add_hook('storage_init', array($this, 'storage_init'));
            $this->add_hook('message_objects', array($this, 'warn'));
            $this->add_hook('messages_list', array($this, 'mlist'));

            // Get RCMAIL object
            $RCMAIL = rcmail::get_instance();

            // Get config
            $this->org_mail_regex = $RCMAIL->config->get('org_email_regex');
            $this->x_spam_status_header = $RCMAIL->config->get('x_spam_status_header');
            $this->x_spam_level_header = $RCMAIL->config->get('x_spam_level_header');
            $this->received_spf_header = $RCMAIL->config->get('received_spf_header');
            $this->spam_level_threshold = $RCMAIL->config->get('spam_level_threshold');
            $this->avatar_images = $RCMAIL->config->get('avatar_images');
        }

        public function storage_init($p)
        {
            $p['fetch_headers'] = trim(($p['fetch_headers'] ?? '')
                . ' ' . strtoupper($this->x_spam_status_header)
                . ' ' . strtoupper($this->x_spam_level_header)
                . ' ' . strtoupper($this->received_spf_header)
            );
            return $p;
        }

        public function warn($args)
        {
            $this->add_texts('localization/');

            // Preserve exiting headers
            $content = $args['content'];
            $message = $args['message'];

            // Safety check
            if ($message === NULL || $message->sender === NULL || $message->headers->others === NULL) {
                return array();
            }

            // Warn users if mail from outside organization
            // Derive sender address safely (sender may be false or missing)
            $from_mailto = '';
            if (is_array($message->sender) && !empty($message->sender['mailto'])) {
                $from_mailto = $message->sender['mailto'];
            } else {
                // Fallback to "From" header
                $decoded_from = rcube_mime::decode_address_list($message->from ?? '', 1, true, null, false);
                if (is_array($decoded_from) && !empty($decoded_from)) {
                    $first_from = reset($decoded_from);
                    if (is_array($first_from) && !empty($first_from['mailto'])) {
                        $from_mailto = $first_from['mailto'];
                    }
                }
            }
            if (!empty($from_mailto) && $this->addressExternal($from_mailto)) {
                array_push($content, '<div class="notice warning">' . $this->gettext('from_outsite') . '</div>');
            }
            // Check X-Spam-Status
            if ($this->isSpam($message->headers)) {
                array_push($content, '<div class="notice error">' . $this->gettext('posible_spam') . '</div>');
            }

            // Check Received-SPF
            if ($this->spfFails($message->headers)) {
                array_push($content, '<div class="notice error">' . $this->gettext('spf_fail') . '</div>');
            }

            return array('content' => $content);
        }

        public function mlist($p)
        {
            if (!empty($p['messages'])) {
                $RCMAIL = rcmail::get_instance();

                // Check if avatars disabled
                if (!$RCMAIL->config->get('avatars', true)) return;

                $banner_avatar = array();
                
                foreach ($p['messages'] as $index => $message) {
                    // Create entry
                    $banner_avatar[$message->uid] = array();

                    // SAFER: decode first address, compute defaults, avoid null-indexing
                    $decoded_from = rcube_mime::decode_address_list($message->from ?? '', 1, true, null, false);
                    $from = (is_array($decoded_from) && !empty($decoded_from)) ? reset($decoded_from) : null;

                    // Defaults
                    $name = '??';
                    $color = '999999';
                    $from_mailto = '';

                    if (is_array($from)) {
                        $from_mailto = $from['mailto'] ?? '';
                        $name_source = $from['name'] ?? $from_mailto;
                        $name_source = preg_replace("/[^A-Za-z0-9 ]/", '', (string)$name_source);
                        $name = strtoupper((string) mb_substr($name_source, 0, 1));
                        if (!empty($from_mailto)) {
                            $color = substr(md5($from_mailto), 0, 6);
                        }
                    }

                    // Warn hexagon for external sender (config-controlled)
                    if ($RCMAIL->config->get('avatars_external_hexagon', true) && !empty($from_mailto) && $this->addressExternal($from_mailto)) {
                        $banner_avatar[$message->uid]['warn'] = 1;
                    }

                    $banner_avatar[$message->uid]['name']  = $name;
                    $banner_avatar[$message->uid]['from']  = $from_mailto;
                    $banner_avatar[$message->uid]['color'] = $color;
                }

                $RCMAIL->output->set_env('banner_avatar', $banner_avatar);
                $RCMAIL->output->set_env('banner_avatar_images', $this->avatar_images);
            }

            return $p;
        }

        private function first($obj) {
            return (isset($obj) && is_array($obj)) ? $obj[0] : $obj;
        }

        private function addressExternal($address) {
            $addr = (string) ($address ?? '');
            if ($addr === '') return true; // treat unknown as external
            return (!preg_match($this->org_mail_regex, $addr));
        }

        private function spfFails($headers) {
            $spfStatus = $this->first($headers->others[strtolower($this->received_spf_header)] ?? null);
            return (isset($spfStatus) && (strpos(strtolower($spfStatus), 'pass') !== 0));
        }

        private function isSpam($headers) {
            $spamStatus = $this->first($headers->others[strtolower($this->x_spam_status_header)] ?? null);
            if (isset($spamStatus) && (strpos(strtolower($spamStatus), 'yes') === 0)) return true;

            $spamLevel = $this->first($headers->others[strtolower($this->x_spam_level_header)] ?? null);
            return (isset($spamLevel) && substr_count($spamLevel, '*') >= $this->spam_level_threshold);
        }
    }

