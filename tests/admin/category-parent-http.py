"""Placing a category in the category tree, through the real front controller with a temporary database.

Run with: python3 -B tests/admin/category-parent-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
A category is never saved below itself or one of its subcategories, at any depth and for every kind of category, and
never below a category of another tenant, kind or shop, or a deleted or missing one: the save is refused with a message
and nothing changes. A valid move, also of a category with subcategories, is saved. A new category and a copy keep to
the same rule. The edit page of a category of an older tree saved with a loop still opens, so it can be placed elsewhere."""
import re
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

REFUSED = {'ok': False, 'message': 'MESSAGES_CATEGORY_PARENT_INVALID'}
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    site.sql("""
INSERT INTO category (id, title, type, parentid, shopid, ordering, activated, clientid, deleted) VALUES
  (101, 'Kälte', 'item', 0, 0, 1, 1, 1, 0),
  (102, 'Kühler', 'item', 101, 0, 1, 1, 1, 0),
  (103, 'Kompaktkühler', 'item', 102, 0, 1, 1, 1, 0),
  (104, 'Zubehör', 'item', 0, 0, 2, 1, 1, 0),
  (105, 'Händler', 'contact', 0, 0, 1, 1, 1, 0),
  (106, 'Großhandel', 'contact', 105, 0, 1, 1, 1, 0),
  (107, 'Fremd', 'item', 0, 0, 1, 1, 2, 0),
  (108, 'Gelöscht', 'item', 0, 0, 3, 1, 1, 1),
  (109, 'Altbestand', 'item', 105, 0, 4, 1, 1, 0),
  (110, 'Website', 'shop', 0, 1, 1, 1, 1, 0),
  (111, 'Produkte', 'shop', 110, 1, 1, 1, 1, 0),
  (112, 'Andere Website', 'shop', 0, 2, 1, 1, 1, 0),
  (113, 'Kreis A', 'item', 114, 0, 5, 1, 1, 0),
  (114, 'Kreis B', 'item', 113, 0, 6, 1, 1, 0);
""")

    def parents():
        return dict(site.rows('SELECT id, parentid FROM category WHERE id BETWEEN 101 AND 114 ORDER BY id'))

    admin = Client(site)

    def save(record, parent):
        status, answer = admin.save('category', record, {'parentid': str(parent)})
        check(status == 200, 'Saving category %s returned %s' % (record, status))
        return answer

    # The edit page offers neither the category itself nor its subcategories as parent.
    status, page = admin.get('/admin/category/edit/id/101')
    select = re.search(r'<select[^>]*name="parentid".*?</select>', page, re.S)
    check(status == 200 and select, 'Category edit page did not open: %s' % status)
    offered = set(re.findall(r'value="(\d+)"', select.group(0)))
    check('104' in offered and not offered & {'101', '102', '103', '105', '107', '113'}, 'Parent choice offers %s' % sorted(offered))

    before = parents()
    for record, parent, case in [(101, 101, 'itself'), (101, 102, 'its subcategory'), (101, 103, 'a subcategory three levels down'),
                                 (102, 103, 'its subcategory'), (101, 107, 'a category of another tenant'),
                                 (101, 105, 'a category of another kind'), (101, 108, 'a deleted category'),
                                 (101, 999, 'a missing category'), (101, 'x', 'no category'), (105, 106, 'its contact subcategory'),
                                 (110, 111, 'its shop subcategory'), (111, 112, 'a category of another shop')]:
        answer = save(record, parent)
        check(answer == REFUSED, 'Category %s saved below %s: %s' % (record, case, answer))
        check(parents() == before, 'A refused move of category %s below %s changed the tree' % (record, case))

    # Valid moves, also of a category with subcategories and back to a main category.
    for record, parent in [(103, 104), (101, 104), (101, 0), (103, 102)]:
        answer = save(record, parent)
        check(answer.get('ok') is True and site.value('SELECT parentid FROM category WHERE id = %d' % record) == str(parent),
              'Valid move of category %s below %s was not saved: %s' % (record, parent, answer))

    # An older tree saved with a loop: the edit page opens, the loop cannot be extended, and a move out of it is saved.
    started = time.monotonic()
    status, page = admin.get('/admin/category/edit/id/113')
    check(status == 200 and 'Kreis A' in page and time.monotonic() - started < 20, 'Edit page of a category in a loop did not open: %s' % status)
    check(save(101, 113).get('ok') is True, 'A move below a category of an older loop did not end')
    check(save(113, 0).get('ok') is True and site.value('SELECT parentid FROM category WHERE id = 113') == '0', 'A category could not be moved out of a loop')
    check(save(113, 114) == REFUSED, 'A loop was saved again')
    site.sql('UPDATE category SET parentid = 0 WHERE id = 101')

    # A new category: below a valid parent it is created there, below a foreign or own subcategory loop never.
    count = site.value('SELECT COUNT(*) FROM category')
    status, page = admin.request('/admin/category/add/type/item/parentid/107', {}, {'X-DEWAWI-CSRF': admin.token})
    check(status == 200 and site.value('SELECT COUNT(*) FROM category') == count and 'Die Kategorie kann dort nicht eingeordnet werden' in page,
          'A new category was placed below a category of another tenant: %s' % status)
    status, page = admin.request('/admin/category/add/type/item/parentid/102', {}, {'X-DEWAWI-CSRF': admin.token})
    check(status == 200 and site.value("SELECT COUNT(*) FROM category WHERE parentid = 102 AND clientid = 1 AND type = 'item'") == '2',
          'A new category was not created below a valid parent: %s' % status)

    # A copy keeps a valid parent; a copy of a category below a parent of another kind is refused.
    admin.get('/admin/category/index/type/item')
    status, answer = admin.ajax('/admin/category/copy/id/103', {})
    check(status == 200 and answer.get('ok') is True and site.value('SELECT parentid FROM category WHERE id = %d' % int(answer.get('id', 0))) == '102',
          'Copy of a category was not saved below its parent: %s %s' % (status, answer))
    count = site.value('SELECT COUNT(*) FROM category')
    status, answer = admin.ajax('/admin/category/copy/id/109', {})
    check(status == 200 and answer == REFUSED and site.value('SELECT COUNT(*) FROM category') == count, 'Copy below an invalid parent: %s %s' % (status, answer))

    check(site.value('SELECT parentid FROM category WHERE id = 107') == '0', 'The category of another tenant was changed')
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d category parent checks' % checks)
finally:
    site.close()
