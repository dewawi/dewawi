<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path(dirname(__DIR__, 2).'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
$checks = 0;
function editorCheck(bool $condition, string $message): void { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
class EditorSaveFixture extends DEEC_Model_DbTable_Entity
{
    public array $stored = [42 => ['id' => 42, 'body' => '<P>Original bytes</P>'], 43 => ['id' => 43, 'body' => '<P>Issued document</P>', 'issued' => 1]];
    public int $writes = 0;
    public function __construct() {}
    public function updateById(int $id, array $data): void { $this->stored[$id] = array_replace($this->stored[$id], $data); $this->writes++; }
    public function getById(int $id): ?array { return $this->stored[$id] ?? null; }
}
foreach (['de_DE', 'en_US'] as $locale) {
    Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
    $form = new DEEC_Form();
    $schema = ['type' => 'html', 'allowTags' => ['a','p','span','br','strong','em','ul','ol','li','h1','h2','h3','h4','h5','h6','img'], 'allowAttribs' => ['style','title','href','id','class','src','alt','width','height']];
    $form->addElement(['name' => 'body', 'type' => 'textarea', 'format' => $schema, 'attribs' => ['class' => 'editor']]);
    $html = '<h2 style="text-align: center; color: #123456">Heading ä 日本語</h2><p><strong>Bold</strong> <em>Italic</em><br><a href="https://example.invalid/reference" title="Existing">Link</a><img src="/erp/media/header/logo.png" alt="Existing image" width="25" height="41"></p><ol><li>Numbered</li></ol><ul><li>Bulleted</li></ul>';
    foreach ([false, true] as $partial) {
        $db = new EditorSaveFixture(); $before = $db->stored; $service = new DEEC_Service_FormSaveService();
        $display = DEEC_Display::rowToFormValues($form, $db->stored[42], $locale);
        editorCheck($display['body'] === $before[42]['body'] && $db->stored === $before && $db->writes === 0, 'Viewing mutated stored HTML');
        $result = $service->save($form, $db, 42, ['body' => $html], $partial);
        editorCheck($result['ok'] && $db->writes === 1, 'Full/partial HTML save rejected');
        $value = $db->stored[42]['body'];
        foreach (['Heading ä 日本語','<strong>Bold</strong>','<em>Italic</em>','<ol>','<ul>','href="https://example.invalid/reference"','src="/erp/media/header/logo.png"','text-align: center','color: #123456'] as $expected) editorCheck(str_contains($value, $expected), 'Permitted HTML lost: '.$expected);
        editorCheck($db->stored[43] === $before[43], 'Another historical row changed');
        editorCheck(json_decode(json_encode($result, JSON_THROW_ON_ERROR), true)['values']['body'] === $value, 'JSON/save HTML differs');
        $form->setValues(['body' => '</textarea><p>Text & "quote"</p>']);
        $rendered = $form->renderElement('body');
        editorCheck(str_contains($rendered, '&lt;/textarea&gt;') && !str_contains($rendered, '</textarea><p>'), 'Unsafe textarea context');
    }
    foreach ([['<p style="color:red;position:fixed;background-image:url(/private)">Allowed</p>', ['color: red'], ['position:', 'background-image:']], ['<p onclick="invalid()">Allowed</p><script>invalid()</script>', ['<p>Allowed</p>'], ['onclick', '<script']], ['<p><img src="data:image/png;base64,AAAA" alt="x"><a href="javascript:invalid()">Text</a></p>', ['Text'], ['data:', 'javascript:']]] as [$input, $keep, $remove]) {
        $value = DEEC_Filter::applyAll(['body' => $input], ['body' => $schema], $locale)['body'];
        foreach ($keep as $token) editorCheck(str_contains($value, $token), 'Allowed server content lost');
        foreach ($remove as $token) editorCheck(!str_contains($value, $token), 'Disallowed server HTML survived');
    }
    $managed = DEEC_Filter::applyAll(['body' => '<p><img src="https://example.invalid/image.png"><img src="/erp/media/header/logo.png" alt="managed"></p>'], ['body' => $schema + ['managedMediaOnly' => true]], $locale)['body'];
    editorCheck(!str_contains($managed, 'example.invalid') && str_contains($managed, '/erp/media/header/logo.png'), 'Managed-media-only contract changed');
    $stringForm = new DEEC_Form();$stringForm->addElement(['name' => 'header', 'type' => 'textarea', 'format' => ['type' => 'string']]);
    editorCheck($stringForm->isValidPartial(['header' => '<P>Stored document text</P>']) && $stringForm->getFilteredValuesPartial(['header' => '<P>Stored document text</P>'])['header'] === '<P>Stored document text</P>', 'Existing document string contract generalized into HTML filtering');
}
echo 'PASS: '.$checks." editor HTML, full/partial save, display, source context, style/URL/media and historical-row checks\n";
