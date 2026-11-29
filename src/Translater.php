<?php

declare(strict_types=1);

namespace Dotclear\Plugin\translater;

use Dotclear\App;
use Dotclear\Helper\File\Files;
use Dotclear\Helper\File\Path;
use Dotclear\Helper\L10n;
use Dotclear\Helper\Text;
use Dotclear\Module\ModuleDefine;
use Exception;

/**
 * @brief       translater main tools class.
 * @ingroup     translater
 *
 * @author      Jean-Christian Denis
 * @copyright   GPL-2.0 https://www.gnu.org/licenses/gpl-2.0.html
 */
class Translater extends Settings
{
    /**
     * List of modules we could work on.
     *
     * @var     array<string, array<string, TranslaterModule>>  $modules
     */
    private $modules = [];

    /**
     * Construct translater instance.
     *
     * @param   bool    $full   Also load modules
     */
    public function __construct(bool $full = true)
    {
        parent::__construct();

        if ($full) {
            $this->loadModules();
        }
    }

    /// @name modules methods
    //@{
    /**
     * Load array of modules infos by type of modules.
     */
    private function loadModules(): void
    {
        $this->modules = ['theme' => [], 'plugin' => []];

        if (App::themes()->isEmpty()) {
            App::themes()->loadModules(App::blog()->themesPath(), null);
        }

        foreach ([
            App::themes()->getDefines(['state' => ModuleDefine::STATE_ENABLED]),
            App::plugins()->getDefines(['state' => ModuleDefine::STATE_ENABLED]),
        ] as $modules) {
            foreach ($modules as $define) {
                $type = $define->get('type');
                if (in_array($type, ['plugin', 'theme'], true)) {
                    $this->modules[$type][$define->getId()] = new TranslaterModule($this, $define);
                }
            }
        }
    }

    /**
     * Return array of modules infos by type of modules.
     *
     * @param   string  $type   The modules type
     *
     * @return  array<string, TranslaterModule>  The list of modules infos
     */
    public function getModules(string $type = ''): array
    {
        return in_array($type, ['plugin', 'theme']) ?
            $this->modules[$type] :
            array_merge($this->modules['theme'], $this->modules['plugin']);
    }

    /**
     * Return module class of a particular module for a given type of module.
     *
     * @param   string  $type   The module type
     * @param   string  $id     The module id
     *
     * @return  TranslaterModule    The TranslaterModule instance
     */
    public function getModule(string $type, string $id): TranslaterModule
    {
        if (!isset($this->modules[$type][$id])) {
            throw new Exception(
                sprintf(__('Failed to find module %s'), $id)
            );
        }

        return $this->modules[$type][$id];
    }

    /**
     * Return module class of a particular module for a given type of module.
     *
     * @param   TranslaterModule    $module     TranslaterModule instance
     * @param   string              $lang       The lang iso code
     *
     * @return  TranslaterLang  TranslaterLang instance or false
     */
    public function getLang(TranslaterModule $module, string $lang): TranslaterLang
    {
        if (!L10n::isCode($lang)) {
            throw new Exception(
                sprintf(__('Failed find language %s'), $lang)
            );
        }

        return new TranslaterLang($module, $lang);
    }
    //@}

    /// @name helper methods
    //@{
    /**
     * Scan recursively a folder and return files and folders names.
     *
     * @param   string              $path   The path to scan
     * @param   string              $dir    Internal recursion
     * @param   array<int, string>  $res    Internal recursion
     *
     * @return  array<int, string>  List of path
     */
    public static function scandir(string $path, string $dir = '', array $res = []): array
    {
        $path = (string) Path::real($path, false);
        if (empty($path) || !is_dir($path) || !is_readable($path)) {
            return [];
        }

        $files = Files::scandir($path);
        foreach ($files as $file) {
            if (in_array($file, ['.', '..'])) {
                continue;
            }

            if (is_dir($path . '/' . $file)) {
                $res[] = $file;
                $res   = self::scandir($path . '/' . $file, $dir . '/' . $file, $res);
            } else {
                $res[] = empty($dir) ? $file : $dir . '/' . $file;
            }
        }

        return $res;
    }

    /**
     * Encode a string.
     *
     * @param   string  $str    The string to encode
     *
     * @return  string  The encoded string
     */
    public static function encodeMsg(string $str): string
    {
        // Strings are already unescaped by extractPhpMsgs()
        return Text::toUTF8(trim($str));
    }

    /**
     * Unescape a PHP quoted string as PHP does.
     *
     * @param   string  $str    The string with its quotes
     *
     * @return  string  The string without quotes nor escapes
     */
    public static function unquotePhpString(string $str): string
    {
        $quote = substr($str, 0, 1);
        $str   = substr($str, 1, -1);

        // Single quotes only know \' and \\, double quotes know \n, \t, \", \\, \$ and others
        return $quote === "'" ?
            str_replace(['\\\\', "\\'"], ['\\', "'"], $str) :
            stripcslashes(str_replace('\\$', '$', $str));
    }

    /**
     * Clean a po string.
     *
     * @param   string  $string     The string to clean
     * @param   bool    $reverse    Un/escape string
     *
     * @return  string  The cleaned string
     */
    public static function poString(string $string, bool $reverse = false): string
    {
        if ($reverse) {
            // Dotclear po parser only reads \n, \" and \\ (L10n::cleanPoString()): keep only "\n" line breaks, tabs as they are
            $string = self::cleanLineBreaks($string);
            $smap   = ['\\', '"', "\n"];
            $rmap   = ['\\\\', '\\"', '\\n"' . "\n" . '"'];

            return trim((string) str_replace($smap, $rmap, $string));
        }
        $smap = ['/"\s+"/', '/\\\\n/', '/\\\\r/', '/\\\\t/', '/\\\"/'];
        $rmap = ['', "\n", "\r", "\t", '"'];

        return trim((string) preg_replace($smap, $rmap, $string));
    }

    /**
     * Convert Windows and old Mac line breaks to "\n".
     *
     * Browsers send line breaks of form fields as "\r\n",
     * while strings read from source code use "\n".
     *
     * @param   string  $string     The string to clean
     *
     * @return  string  The cleaned string
     */
    public static function cleanLineBreaks(string $string): string
    {
        return str_replace(["\r\n", "\r"], "\n", $string);
    }

    /**
     * Try if a file is a po file.
     *
     * @param   string  $file The path to test
     *
     * @return  bool    Success
     */
    public static function isPoFile(string $file): bool
    {
        return Files::getExtension($file) == 'po';
    }

    /**
     * Try if a file is a .lang.php file.
     *
     * @param   string  $file   The path to test
     *
     * @return  bool    Success
     */
    public static function isLangphpFile(string $file): bool
    {
        return Files::getExtension($file) == 'php' && stristr($file, '.lang.php');
    }

    /**
     * Check limit number of backup for a module.
     *
     * @param   string  $id     The module id
     * @param   string  $root   The backups root
     * @param   int     $limit  The backups limit
     * @param   bool    $throw  Silently failed
     *
     * @return  bool    True if limit is riched
     */
    public static function isBackupLimit(string $id, string $root, int $limit = 10, bool $throw = false): bool
    {
        if (!$limit) {
            return false;
        }

        $count = 0;
        foreach (self::scandir($root) as $file) {
            if (!is_dir($root . '/' . $file)
                && preg_match('/^(l10n-' . $id . '(.*?).bck.zip)$/', $root)
            ) {
                $count++;
            }
        }

        # Limite exceed
        if ($count >= $limit) {
            if ($throw) {
                throw new Exception(
                    sprintf(__('Limit of %s backups for module %s exceed'), $limit, $id)
                );
            }

            return true;
        }

        return false;
    }

    /**
     * Extract messages from a php contents.
     *
     * support plurals
     *
     * @param   string  $content    The contents
     * @param   string  $func       The function name
     *
     * @return  array<int<0, max>, array{0: array<int,string>, 1: int}> The messages
     */
    public static function extractPhpMsgs(string $content, string $func = '__'): array
    {
        $duplicate = $final_strings = $lines = [];
        // split content by line to combine match/line on the end
        $content = str_replace("\r\n", "\n", $content);
        $o       = 0;
        $parts   = explode("\n", $content);
        foreach ($parts as $li => $part) {
            $m = explode($func . '(', $part);
            for ($i = 1; $i < count($m); $i++) {
                $lines[$o] = $li + 1;
                $o++;
            }
        }
        // split content by translation function
        $parts = explode($func . '(', $content);
        // remove fisrt element from array
        array_shift($parts);
        // walk through parts
        $p = 0;
        foreach ($parts as $part) {
            // should start with quote
            if (!in_array(substr($part, 0, 1), ['"', "'"])) {
                $p++;

                continue;
            }
            // put back first parenthesis
            $part = '(' . $part;
            // find pairs of parenthesis
            preg_match_all("/\((?:[^\)\(]+|(?R))*+\)/s", $part, $subparts);
            // find quoted strings (single or double), with escaped quotes inside
            preg_match_all('/\'(?:[^\'\\\\]|\\\\.)+\'|"(?:[^"\\\\]|\\\\.)+"/s', $subparts[0][0] ?? '', $strings);
            // strings exist
            if (!empty($strings[0])) {
                // remove quotes and escapes
                $strings[0] = array_map(self::unquotePhpString(...), $strings[0]);
                // filter duplicate strings (only check first string for plurals form)
                if (!in_array($strings[0][0], $duplicate)) {
                    // fill final array
                    $final_strings[] = [$strings[0], $lines[$p]];
                    $duplicate[]     = $strings[0][0];
                }
            }
            $p++;
        }

        return $final_strings;
    }

    /**
     * Extract messages from a tpl contents.
     *
     * @param   string  $content    The contents
     * @param   string  $func       The function name
     *
     * @return  array<int<0, max>, array{0: array<int,string>, 1: int}> The messages
     */
    public static function extractTplMsgs(string $content, string $func = 'tpl:lang'): array
    {
        $duplicate = $final_strings = $lines = [];
        // split content by line to combine match/line on the end
        $content = str_replace("\r\n", "\n", $content);
        $o       = 0;
        $parts   = explode("\n", $content);
        foreach ($parts as $li => $part) {
            $m = explode('{{' . $func . ' ', $part);
            for ($i = 1; $i < count($m); $i++) {
                $lines[$o] = $li + 1;
                $o++;
            }
        }
        // split content by translation function
        if (!preg_match_all('/\{\{' . preg_quote($func, '/') . '\s([^}]+)\}\}/', $content, $parts)) {
            return $final_strings;
        }
        // walk through parts
        $p = 0;
        foreach ($parts[1] as $part) {
            // Dotclear replaces line breaks and spaces by a single space (Tpl::l10n())
            $part = trim((string) preg_replace('/\s+/', ' ', $part));
            // strings exist
            if (!empty($part)) {
                // filter duplicate strings
                if (!in_array($part, $duplicate)) {
                    // fill final array
                    $final_strings[] = [[$part], $lines[$p]];
                    $duplicate[]     = $part;
                }
            }
            $p++;
        }

        return $final_strings;
    }
    //@}
}
