"""Actual contact address form, global auto-save and status polling in Chromium."""
from pathlib import Path
import importlib.util
import sys

root = Path(__file__).resolve().parents[2]
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('auto_webdriver', root / 'tests/site/accessibility-http.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
driver = module.WebDriver()
origin = sys.argv[1]
checks = 0
try:
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setBlockedURLs', 'params': {'urls': ['https://*']}})
    for width in [1280, 390]:
        driver.command('POST', '/goog/cdp/execute', {'cmd': 'Emulation.setDeviceMetricsOverride', 'params': {'width': width, 'height': 900, 'deviceScaleFactor': 1, 'mobile': width == 390}})
        driver.navigate(origin + '/erp/geocoding-fixture')
        driver.wait("return !!document.querySelector('[data-contact-geocoding]')")
        assert driver.execute('return document.documentElement.scrollWidth<=innerWidth'), 'Responsive form overflow'
        assert driver.execute("return document.querySelector('[data-contact-geocoding]').getAttribute('role')==='status'"), 'Missing restrained status semantics'
        driver.execute("window.saved=0;$(document).ajaxComplete(function(e,x,s){if(s.url.includes('/contacts/address/edit'))window.saved++});$('.dw-multiform__item [name=city]').val('Browser City '+innerWidth).trigger('change');")
        driver.wait('return window.saved===1')
        driver.wait("return document.querySelector('[data-contact-geocoding]').textContent==='Standortermittlung nicht freigegeben'")
        assert driver.execute("return !document.querySelector('[name=city]').disabled&&!window.isDirty"), 'Auto-save blocked or left dirty'
        driver.execute("$('.dw-multiform__item [name=city]').val('').trigger('change');")
        driver.wait('return window.saved===2')
        driver.wait("return document.querySelector('[data-contact-geocoding]').textContent==='Adresse für Standortermittlung unvollständig'")
        driver.navigate(origin + '/erp/geocoding-fixture')
        driver.wait("return document.querySelector('[data-contact-geocoding]')?.textContent==='Adresse für Standortermittlung unvollständig'")
        checks += 6
    print('PASS:', checks, 'desktop/mobile form, real global auto-save, polling and reopen checks')
finally:
    driver.close()
