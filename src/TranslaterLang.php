<?php

declare(strict_types=1);

namespace Dotclear\Plugin\translater;

use Dotclear\App;
use Dotclear\Helper\File\Files;
use Dotclear\Helper\File\Path;
use Dotclear\Helper\L10n;
use Dotclear\Module\ModuleDefine;

/**
 * @brief       translater lang tools class.
 * @ingroup     translater
 *
 * @author      Jean-Christian Denis
 * @copyright   GPL-2.0 https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @phpstan-type TranslaterMsgId array{msgid: string, msgid_plural: string, file: string, line: int}
 * @phpstan-type TranslaterMsgStr array{msgid: string, msgid_plural: string, msgstr: array<int, string>, lang: string, type: string, path: string, file: string, group: string}
 * @phpstan-type TranslaterOtherMsgStr array{msgstr: array<int, string>, module: string, file: string}
 * @phpstan-type TranslaterMessage array{files: array<int, array{0?: string, 1?: int}>, group: string, plural: string, msgstr: array<int, string>, in_dc: bool, o_msgstrs: array<int, TranslaterOtherMsgStr>}
 */
class TranslaterLang
{
    /**
     * Lang name.
     *
     * @var     string  $name
     */
    public readonly string $name;

    /**
     * Lang plural forms after the singular one (1, 2…).
     *
     * @var     array<int, string>  $plural
     */
    public readonly array $plural;

    /**
     * Lang number of forms (singular and plurals).
     *
     * @var     int     $nplurals
     */
    public readonly int $nplurals;

    /**
     * Lang plural expression, empty if unknown.
     *
     * @var     string  $plural_expression
     */
    public readonly string $plural_expression;

    /**
     * Constructor.
     *
     * @param   TranslaterModule    $module     The module
     * @param   string              $code       The lang code
     */
    public function __construct(
        private TranslaterModule $module,
        public readonly string $code
    ) {
        $this->name = L10n::getLanguageName($code);

        // Core expressions are nested "condition ? form : …", one form more than the "?" (ex: 3 forms in Russian)
        $expression = trim(L10n::getLanguagePluralExpression($code));
        while (str_ends_with($expression, ')') && substr_count($expression, ')') > substr_count($expression, '(')) {
            $expression = trim(substr($expression, 0, -1));
        }
        $this->plural_expression = $expression;
        $this->nplurals          = str_contains($expression, '?') ? substr_count($expression, '?') + 1 : 2;
        $this->plural            = array_map(strval(...), range(1, $this->nplurals - 1));
    }

    /**
     * Get a lang messages.
     *
     * @return  array<string, TranslaterMessage>   The messages ids and translations
     */
    public function getMessages(): array
    {
        $res         = [];
        $m_msgids    = $this->getMsgIds();
        $m_msgstrs   = $this->getMsgStrs();
        $m_o_msgstrs = [];

        foreach ($this->module->translater->getModules() as $module) {
            if ($module->id != $this->module->id) {
                $m_o_msgstrs[$module->id] = $this->module->translater->getLang($module, $this->code)->getMsgStrs();
            }
        }

        # Add Dotclear str
        $dc_define               = (new ModuleDefine('dotclear'))->set('root', App::config()->dotclearRoot());
        $dc_module               = new TranslaterModule($this->module->translater, $dc_define);
        $dc_lang                 = new TranslaterLang($dc_module, $this->code);
        $m_o_msgstrs['dotclear'] = $dc_lang->getMsgStrs();

        # From id list
        foreach ($m_msgids as $rs) {
            if (!isset($res[$rs['msgid']])) {
                $res[$rs['msgid']] = [
                    'files'     => [],
                    'group'     => 'main',
                    'plural'    => $rs['msgid_plural'],
                    'msgstr'    => [''],
                    'in_dc'     => false,
                    'o_msgstrs' => [],
                ];
            }
            $res[$rs['msgid']]['files'][] = [trim($rs['file'], '/'), $rs['line']];
        }

        # From str list
        foreach ($m_msgstrs as $rs) {
            if (!isset($res[$rs['msgid']])) {
                $res[$rs['msgid']] = [
                    'files'     => [[]],
                    'group'     => $rs['group'],
                    'plural'    => $rs['msgid_plural'],
                    'msgstr'    => $rs['msgstr'],
                    'in_dc'     => false,
                    'o_msgstrs' => [],
                ];
            } else {
                $res[$rs['msgid']]['group']  = $rs['group'];
                $res[$rs['msgid']]['plural'] = $rs['msgid_plural'];
                $res[$rs['msgid']]['msgstr'] = $rs['msgstr'];
            }
        }

        # From others str list
        foreach ($m_o_msgstrs as $o_module => $o_msgstrs) {
            foreach ($o_msgstrs as $rs) {
                if (!isset($res[$rs['msgid']])) {
                    continue;
                }

                $res[$rs['msgid']]['o_msgstrs'][] = [
                    'msgstr' => $rs['msgstr'],
                    'module' => (string) $o_module,
                    'file'   => $rs['file'],
                ];
                if ($o_module === 'dotclear') {
                    $res[$rs['msgid']]['in_dc'] = true;
                }
            }
        }

        return $res;
    }

    /**
     * Get messages ids.
     *
     * @return array<int, TranslaterMsgId>     The messages ids
     */
    public function getMsgIds(): array
    {
        $res      = [];
        $scan_ext = ['php'];
        if ($this->module->translater->scan_tpl) {
            $scan_ext[] = 'html';
        }

        $files = Translater::scandir($this->module->root);
        foreach ($files as $file) {
            $extension = Files::getExtension($file);
            if (is_dir($this->module->root . DIRECTORY_SEPARATOR . $file) || !in_array($extension, $scan_ext)) {
                continue;
            }
            $contents = file_get_contents($this->module->root . '/' . $file);
            $msgs     = [];
            if ($extension == 'php') {
                # php files
                $msgs = Translater::extractPhpMsgs((string) $contents);
            } else {
                # tpl files
                $msgs = Translater::extractTplMsgs((string) $contents);
            }
            foreach ($msgs as $msg) {
                $res[] = [
                    'msgid'        => Translater::encodeMsg($msg[0][0]),
                    'msgid_plural' => empty($msg[0][1]) ? '' : Translater::encodeMsg($msg[0][1]),
                    'file'         => $file,
                    'line'         => $msg[1],
                ];
            }

            unset($contents);
        }

        return $res;
    }

    /**
     * Get messages translations.
     *
     * @return  array<int, TranslaterMsgStr>   The messages translations
     */
    public function getMsgStrs(): array
    {
        $res = $scanned = [];

        $langs = $this->module->getLangsPath();
        if (!isset($langs[$this->code])) {
            return $res;
        }

        foreach ($langs[$this->code] as $file) {
            if (in_array($file, $scanned)) {
                continue;
            }
            $scanned[] = $file;
            $path      = Path::clean($this->module->locales . DIRECTORY_SEPARATOR . $file);

            if (Translater::isPoFile($file)) {
                $po = L10n::parsePoFile($path);
                if (!is_array($po)) {
                    continue;
                }
                $entries = $po[1];
                foreach ($entries as $entry) {
                    if (!isset($entry['msgid']) || !is_string($entry['msgid'])) {
                        continue;
                    }
                    $res[] = [
                        'msgid'        => $entry['msgid'],
                        'msgid_plural' => is_string($entry['msgid_plural'] ?? null) ? $entry['msgid_plural'] : '',
                        'msgstr'       => array_values(is_array($entry['msgstr']) ? $entry['msgstr'] : [$entry['msgstr']]),
                        'lang'         => $this->code,
                        'type'         => 'po',
                        'path'         => $path,
                        'file'         => basename($file),
                        'group'        => str_replace('.po', '', basename($file)),
                    ];
                }
            }
        }

        return $res;
    }
}
