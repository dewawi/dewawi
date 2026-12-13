"""BERGCOLD public fallback uses the existing disposable Inquiry HTTP runner."""
import json


def check_bergcold_http(work, request, state, Inputs, check):
    path = '/?id=912'
    before = state()
    status, page = request(path)
    check(status == 200 and 'BERGCOLD' in page and 'data-current-step="requirements"' in page, 'Opt-in BERGCOLD form unavailable')
    tokens = {key: Inputs(page).values[key] for key in ['csrf_token', 'inquiry_token']}

    def post(values):
        return request(path, dict(tokens, **values))

    check(post({'step': 'contact', 'email': 'bergcold-http@example.test', 'privacy': '1'})[0] == 400, 'BERGCOLD step skipping')
    check(request(path, dict(tokens, step='requirements', csrf_token='bad'))[0] == 400, 'BERGCOLD CSRF bypass')
    status, body = post({'step': 'requirements', 'water': '10', 'ambient': '35', 'load': '0'})
    check(json.loads(body)['status'] == 'error', 'Zero cooling demand accepted')
    status, body = post({'step': 'requirements', 'water': '10', 'ambient': '35', 'load': '35'})
    contact = json.loads(body)['formHtml']
    check(status == 200 and 'data-current-step="contact"' in contact and 'coefficients_C0_to_C9' not in contact and 'data-itemid=' not in contact, 'Public form exposed private candidates')
    values = {'step': 'contact', 'email': 'bergcold-http@example.test', 'privacy': '1', 'sku': 'FORGED', 'bergcold_choice': 'a' * 64, '_selection': 'forged'}
    # A forged or outdated choice is cleared and the selection step returned (409); nothing is stored.
    status, body = post(values)
    check(status == 409 and 'data-itemid=' not in json.loads(body)['formHtml'] and state()['bergcold_inquiries'] == before['bergcold_inquiries'], 'Public caller selected an unpublished machine')
    post(dict(values, back='1'))
    status, body = post({'step': 'requirements', 'water': '7,5', 'ambient': '35', 'load': '36'})
    check(Inputs(json.loads(body)['formHtml']).values.get('bergcold_choice', '') == '', 'Changed requirements retained stale choice')
    values['bergcold_choice'] = ''
    status, body = post(values)
    check(status == 200 and 'gespeichert' in json.loads(body)['formHtml'] and 'Ihr Angebot ist fertig' not in body, 'BERGCOLD manual inquiry not persisted')
    after = state()
    saved = after['bergcold_inquiries'][-1]
    check(saved['sku'] == '' and saved['_selection']['method'] == 'bergcold' and saved['_selection']['eligible'] is False and saved['_selection']['selected'] is None, 'Forged identity or release persisted')
    check(float(saved['_selection']['inputs']['water_outlet_degC']) == 7.5 and float(saved['_selection']['inputs']['required_cooling_kW']) == 36, 'Latest requirements not revalidated')
    check('bergcold_publication_required' in saved['_selection']['reasons'] and 'bergcold' not in saved['_selection'], 'Private evidence appeared in public result')
    check(after['quotes'] == before['quotes'], 'BERGCOLD generated an automatic quote')
    post(values)
    check(len(state()['bergcold_inquiries']) == len(after['bergcold_inquiries']), 'BERGCOLD replay duplicate')
    # Opening another form keeps this form's draft; its tokens are never accepted by the other form.
    request('/?id=865')
    status, body = request('/?id=865', dict(tokens, step='contact', email='bergcold-http@example.test', privacy='1', bergcold_choice=''))
    check(status in (400, 409) and json.loads(body)['status'] in ('error', 'expired') and len(state()['bergcold_inquiries']) == len(after['bergcold_inquiries']), 'Cross-form stale token accepted')
    post(values)
    check(len(state()['bergcold_inquiries']) == len(after['bergcold_inquiries']), 'Parallel form lost its draft or duplicated the inquiry')
    print('PASS: BERGCOLD public fallback, CSRF/tokens, no private publication, tamper rejection, navigation, canonical inputs, manual persistence and replay')
