"""Render the actual views, then exercise their shared JavaScript in Chromium."""
from pathlib import Path
import importlib.util
import subprocess
import sys
import tempfile

root = Path(__file__).resolve().parents[2]
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('dewawi_position_browser', root / 'tests/site/accessibility-http.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
with tempfile.TemporaryDirectory(prefix='dewawi-position-sets-ui-') as folder:
    for locale in ['de_DE', 'en_US']:
        result = subprocess.run(['php', str(root / 'tests/documents/position-sets-ui-fixture.php'), locale, folder], text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        print(result.stdout.strip())
        if result.returncode:
            raise SystemExit(result.returncode)
    browser = module.WebDriver()
    try:
        for width in [375, 1440]:
            browser.emulate_viewport(width, 1000)
            for locale in ['de_DE', 'en_US']:
                for case in ['A', 'B', 'C', 'readonly']:
                    browser.navigate((Path(folder) / (locale + '-' + case + '.html')).as_uri())
                    state = browser.execute("""return {
                        errors:fixtureErrors, totals:document.querySelectorAll('#total').length,
                        subtotal:document.querySelectorAll('#subtotal').length,
                        masters:document.querySelectorAll('.is-master').length,
                        children:document.querySelectorAll('.is-child').length,
                        selectors:document.querySelectorAll('.dw-position-group-select').length,
                        titles:document.querySelectorAll('[data-controller=positionset]').length,
                        newGroup:document.querySelectorAll('[data-action=add-position-set]').length,
                        ungroup:document.querySelectorAll('[data-action=delete-position-set-grouping]').length,
                        copy:document.querySelectorAll('[data-action=copy-position-set]').length,
                        overflow:document.documentElement.scrollWidth>innerWidth
                    };""")
                    assert not state['errors'] and not state['overflow'], (locale, width, case, state)
                    assert state['totals'] == state['subtotal'] == state['children'] == 1, state
                    assert state['masters'] == (3 if case == 'B' else 2), state
                    if case == 'readonly':
                        assert state['selectors'] == state['titles'] == state['newGroup'] == state['ungroup'] == 0, state
                    elif case == 'A':
                        assert state['newGroup'] == 1 and state['copy'] == state['ungroup'] == state['titles'] == state['selectors'] == 0, state
                    else:
                        assert state['copy'] == state['ungroup'] == state['titles'] == 3, state
                        assert state['selectors'] == state['masters'], state
                        result = browser.execute("""fixtureCalls=[]; var s=$('.is-master[data-id=10] .dw-position-group-select');s.val('2').trigger('change');return fixtureCalls;""")
                        assert len(result) == 2 and '/position/apply/' in result[0]['url'] and '/id/10/setid/2' in result[0]['url'] and '/position/index/' in result[1]['url'], result
                        result = browser.execute("""fixtureCalls=[]; failRequest=true;$('.is-master[data-id=10] .dw-position-group-select').val('3').trigger('change');return {calls:fixtureCalls,value:$('.is-master[data-id=10] .dw-position-group-select').val(),errors:fixtureErrors};""")
                        assert len(result['calls']) == 1 and result['value'] == ('2' if case == 'B' else '0') and not result['errors'], result
                        for action, path in [('copy-position-set','copy'), ('sort-position-set-down','sort'), ('delete-position-set-grouping','apply')]:
                            result = browser.execute("""fixtureCalls=[];failRequest=false;$('[data-action=""" + action + """]').first().trigger('click');return fixtureCalls;""")
                            assert len(result) == 2 and '/positionset/' + path + '/' in result[0]['url'], (action, result)
                        result = browser.execute("""fixtureCalls=[];var title=$('[data-controller=positionset]').first();title.trigger('click');var field=title.next('.editableValue');field.val('Changed group').trigger('change');return fixtureCalls;""")
                        assert len(result) == 1 and '/positionset/edit/' in result[0]['url'], result
                        result = browser.execute("""var title=$('[data-controller=positionset][data-id=3]');title.trigger('click');return {label:title.text().trim(), value:title.next('.editableValue').val()};""")
                        assert result['label'] and result['value'] == '', result
                        result = browser.execute("""var title=$('[data-controller=positionset][data-id=1]');title.trigger('click');title.next('.editableValue').val('').trigger('change');return {label:title.text().trim(),option:$('.dw-position-group-select option[value=1]').first().text()};""")
                        assert result['label'] and result['label'] == result['option'], result
                    print('PASS: position sets ' + locale + '/' + str(width) + '/' + case + '; actual markup, totals, readonly, AJAX and responsive layout')
    finally:
        browser.close()
