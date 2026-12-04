"""Check numeric blur/change formatting with the real plugins and shared JavaScript."""
from pathlib import Path
import importlib.util
import json
import sys
import tempfile

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('number_driver', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

driver = None
checks = 0
try:
    driver = browser.WebDriver()
    with tempfile.TemporaryDirectory(prefix='dewawi-number-formatting-') as directory:
        for locale, raw, expected, precise in [('de-DE', '1234,5678', '1.234,57', '1.234,5678'), ('en-US', '1234.5678', '1,234.57', '1,234.5678')]:
            scripts = [
                'library/jQuery/jquery-1.12.4.min.js',
                'library/jQuery/formatCurrency/jquery.formatCurrency-1.4.0.min.js',
                'library/jQuery/formatCurrency/i18n/jquery.formatCurrency.' + locale + '.js',
                'library/jQuery/datepicker/datepicker.min.js',
                'library/jQuery/jquery.cookie.js',
                'library/jQuery/jquery.autosize.min.js',
            ]
            html = '<!doctype html><html><head><meta charset="UTF-8"></head><body>'
            html += '<input id="amount" class="number" name="amount"><div class="dw-positions"><input id="position-price" class="number" name="price"><input id="quantity" class="number" name="quantity"></div><button id="next">Next</button>'
            html += '<script>window.fixtureErrors=[];window.requests=[];addEventListener("error",function(e){fixtureErrors.push(e.message)});var baseUrl="/fixture",module="items",controller="item",action="audit",id=1,language=' + json.dumps(locale) + ';</script>'
            html += ''.join('<script src="' + (root / script).as_uri() + '"></script>' for script in scripts)
            html += '<script>$.ajax=function(options){requests.push(options.url);throw Error("Unexpected business request")};</script>'
            html += '<script src="' + (root / 'js/global.js').as_uri() + '"></script>'
            html += '<script>$(function(){window.fixtureReady=true});</script></body></html>'
            page = Path(directory) / 'fixture.html'
            page.write_text(html)
            driver.navigate(page.as_uri())
            driver.wait('return window.fixtureReady===true')
            for field, formatted in [('amount', expected), ('position-price', precise), ('quantity', precise)]:
                driver.execute('var field=document.getElementById(arguments[0]);field.focus();field.value=arguments[1];document.getElementById("next").focus()', [field, raw])
                value = driver.execute('return document.getElementById(arguments[0]).value', [field])
                assert value == formatted, f'{locale}/{field}: blur produced {value!r}, expected {formatted!r}'
                checks += 1
            driver.execute('$("#amount").val(arguments[0]).triggerHandler("change")', [raw])
            assert driver.execute('return $("#amount").val()') == expected, f'{locale}: change formatting regressed'
            checks += 1
            assert driver.execute('return !requests.length&&!fixtureErrors.length'), f'{locale}: unexpected request or JavaScript error'
            checks += 1
    print(f'PASS: {checks} numeric blur/change, locale, precision and request-isolation checks')
finally:
    if driver:
        driver.close()
