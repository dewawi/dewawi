"""Payment selection and response-loss recovery on the isolated real checkout."""
import importlib.util
import json
from pathlib import Path
import sys
sys.dont_write_bytecode = True
origin = sys.argv[1]
if not origin.startswith('http://127.0.0.1:'):
    raise SystemExit('Isolated checkout fixture required')
spec = importlib.util.spec_from_file_location('frontend', Path(__file__).with_name('frontend-assets-http.py'))
frontend = importlib.util.module_from_spec(spec)
spec.loader.exec_module(frontend)
frontend.load_assets()
results = []
for width, lang, mode in [(1280, 'de', 'prepayment'), (390, 'de', 'prepayment'), (320, 'en', 'prepayment'), (390, 'de', 'pickup'), (320, 'en', 'pickup'), (390, 'de', 'network'), (320, 'en', 'network')]:
    result = frontend.measure(f'{origin}/_payment-runner?width={width}&lang={lang}&mode={mode}', max(800, width), 1000)
    results.append(result)
    if result['failures']:
        print(json.dumps(results, indent=2))
        raise AssertionError('; '.join(result['failures']))
print(f"PASS: {sum(result['checks'] for result in results)} Chromium payment selection, collection, instructions, immutable receipt, replay guard, response-loss recovery and DE/EN desktop/mobile checks")
