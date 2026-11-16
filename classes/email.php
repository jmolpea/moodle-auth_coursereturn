<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace auth_coursereturn;

/**
 * Course-specific account confirmation email.
 *
 * Builds the same link as core send_confirmation_email(), with a text that names the course
 * and says what happens when the link is opened.
 *
 * @package    auth_coursereturn
 * @copyright  2026 RSMAX Consulting SL
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class email {
    /**
     * Confirmation link for an account, encoded like core does.
     *
     * @param \stdClass $user User record with username and secret.
     * @return string
     */
    public static function confirmation_link(\stdClass $user): string {
        $url = (new \moodle_url('/auth/coursereturn/confirm.php'))->out(false);
        // Encode trailing dots too, so mail clients keep them in the link (as core does).
        $username = str_replace('.', '%2E', urlencode($user->username));
        return $url . '?data=' . $user->secret . '/' . $username;
    }

    /**
     * Subject, plain text and HTML of the confirmation email for an account created from a course page.
     *
     * @param \stdClass $user New user record (id, username, secret, email, names, timecreated).
     * @param \stdClass $course Course the user signed up from.
     * @return \stdClass With subject, text and html.
     */
    public static function build_confirmation(\stdClass $user, \stdClass $course): \stdClass {
        $site = get_site();
        $data = (object)\core_user::get_name_placeholders($user);
        $data->sitename = format_string($site->fullname);
        $data->coursename = flow::course_name($course);
        $data->link = self::confirmation_link($user);
        $data->expires = userdate(
            (int)($user->timecreated ?? time()) + flow::confirmation_ttl(),
            get_string('strftimedatetime', 'langconfig')
        );
        $data->admin = generate_email_signoff();

        $key = get_config('auth_coursereturn', 'autoenrol') ? 'emailconfirmation_enrol' : 'emailconfirmation_course';
        $message = (object)[
            'subject' => get_string('emailconfirmationsubject_course', 'auth_coursereturn', $data),
            'text' => get_string($key, 'auth_coursereturn', $data),
        ];
        $message->html = self::html_body($message->text, $data);
        return $message;
    }

    /**
     * Send the confirmation email for an account created from a course page.
     *
     * @param \stdClass $user New user record (id, username, secret, email, names, timecreated).
     * @param \stdClass $course Course the user signed up from.
     * @return bool Whether the email was sent.
     */
    public static function send_confirmation(\stdClass $user, \stdClass $course): bool {
        $message = self::build_confirmation($user, $course);
        // Sent directly, as core does, so it is not routed to another message processor.
        return email_to_user($user, \core_user::get_support_user(), $message->subject, $message->text, $message->html);
    }

    /**
     * HTML version of the email, built from the same text so customised strings are kept.
     *
     * Paragraphs are separated by blank lines. The paragraph that is only the link becomes a
     * button followed by the full link, and the sign-off is shown apart. Themes can override
     * the template auth_coursereturn/email_confirmation_html.
     *
     * @param string $text Plain text body.
     * @param \stdClass $data Placeholders used in the text (link, sitename, admin).
     * @return string
     */
    public static function html_body(string $text, \stdClass $data): string {
        global $OUTPUT;
        $paragraphs = [];
        $signoff = trim(str_replace("\r\n", "\n", (string)$data->admin));
        foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", $text)) as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '' || $paragraph === $signoff) {
                continue;
            }
            $isbutton = $paragraph === $data->link;
            $paragraphs[] = ['isbutton' => $isbutton, 'html' => $isbutton ? '' : self::text_to_html($paragraph)];
        }
        $colour = self::brand_colour();
        $context = [
            'sitename' => self::plain($data->sitename),
            'siteurl' => (new \moodle_url('/'))->out(false),
            'logourl' => self::logo_url(),
            'paragraphs' => $paragraphs,
            'link' => $data->link,
            'buttonlabel' => get_string('emailbutton', 'auth_coursereturn'),
            'signoff' => $signoff === '' ? '' : self::text_to_html($signoff),
            'brandcolour' => $colour,
            'buttontextcolour' => self::readable_text_colour($colour),
        ];
        return $OUTPUT->render_from_template('auth_coursereturn/email_confirmation_html', $context);
    }

    /**
     * Text without the HTML entities added by format_string(), so it is escaped only once.
     *
     * @param string $text
     * @return string
     */
    private static function plain(string $text): string {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Escaped paragraph with line breaks.
     *
     * @param string $text
     * @return string
     */
    private static function text_to_html(string $text): string {
        return nl2br(s(self::plain($text)), false);
    }

    /**
     * Brand colour of the site theme, else of the core settings, else Moodle's default blue.
     *
     * @return string Six-digit hex colour.
     */
    public static function brand_colour(): string {
        global $CFG;
        foreach ([get_config('theme_' . $CFG->theme, 'brandcolor'), get_config('core_admin', 'brandcolor')] as $colour) {
            $colour = trim((string)$colour);
            if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i', $colour, $m)) {
                $colour = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
            }
            if (preg_match('/^#[0-9a-f]{6}$/i', $colour)) {
                return strtolower($colour);
            }
        }
        return '#0f6cbf';
    }

    /**
     * Dark or white text, whichever contrasts more with the background.
     *
     * @param string $background Six-digit hex colour.
     * @return string
     */
    public static function readable_text_colour(string $background): string {
        $luminance = function (string $hex): float {
            $total = 0.0;
            foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
                $c = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255;
                $c = $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
                $total += $weight * $c;
            }
            return $total;
        };
        $dark = '#1d2125';
        $bg = $luminance($background);
        $withwhite = 1.05 / ($bg + 0.05);
        $withdark = ($bg + 0.05) / ($luminance($dark) + 0.05);
        return $withwhite >= $withdark ? '#ffffff' : $dark;
    }

    /**
     * Absolute URL of the site logo (Site administration > Appearance > Logos), or null.
     *
     * @return string|null
     */
    public static function logo_url(): ?string {
        $logo = get_config('core_admin', 'logo');
        if (empty($logo)) {
            return null;
        }
        return \moodle_url::make_pluginfile_url(
            \context_system::instance()->id,
            'core_admin',
            'logo',
            '480x120/',
            theme_get_revision(),
            $logo
        )->out(false);
    }
}
