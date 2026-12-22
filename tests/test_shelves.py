"""
Shelves, and their links for the OPDS Bookshelf plugin of TRMNL (github.com/bnussbau/trmnl-opds-shelf).

    NEXTCLOUD=35 python3 tests/test_shelves.py
"""
import base64
import os
import tempfile
import unittest
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET

from epubs import COVERS, epub
import server as srv
from server import Server

ATOM = '{http://www.w3.org/2005/Atom}'
THUMBNAIL = 'http://opds-spec.org/image/thumbnail'


class ShelfTest(unittest.TestCase):
    maxDiff = None

    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(cls.temp.cleanup)
        cls.server = Server(os.environ.get('NEXTCLOUD', '34'))
        cls.addClassCleanup(cls.server.stop)
        cls.server.install(srv.APP)
        cls.server.occ('app:enable', 'opds')
        books = os.path.join(cls.temp.name, 'books')
        os.makedirs(os.path.join(books, 'old'))
        epub(os.path.join(books, 'old', 'Ann Author - First Book.epub'), 'First Book', 'Ann Author', 2, COVERS[0])
        with open(os.path.join(books, 'old', 'Ann Author - First Book.txt'), 'w') as f:
            f.write('The same book as text')
        epub(os.path.join(books, 'Ben Writer - Second Book.epub'), 'Second Book', 'Ben Writer', 2, COVERS[1],
             '<dc:creator opf:role="aut">Cy Coauthor</dc:creator>')
        epub(os.path.join(books, 'Dee Doe - Plain Book.epub'), 'Plain <Book> & Co', 'Dee Doe', 3)
        epub(os.path.join(books, 'Eve Else - Not Shelved.epub'), 'Not Shelved', 'Eve Else', 3, COVERS[0])
        cls.server.put(books, '/Books')
        cls.server.settings(root='/Books')
        cls.server.scan()
        cls.ids = {b['title']: b['id'] for b in cls.server.api('/api/books')['books']}

    def setUp(self):
        before = len(self.server.errors())
        self.addCleanup(lambda: self.assertEqual([], self.server.errors()[before:]))

    # -------------------------------------------------------------- helpers

    def titles(self, shelf):
        return [b['title'] for b in self.server.api('/api/shelves/%d' % shelf)['books']]

    def anonymous(self, url):
        """What someone without an account gets"""
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={'Accept': '*/*'}), timeout=60) as response:
                return response.status, response.read(), response.headers
        except urllib.error.HTTPError as e:
            with e:
                return e.code, e.read(), e.headers

    def local(self, link):
        """The link of the server as seen from here"""
        parts = urllib.parse.urlsplit(link)
        return 'http://127.0.0.1:%d%s%s' % (self.server.port, parts.path, '?' + parts.query if parts.query else '')

    def dav(self, method, path, **headers):
        auth = base64.b64encode((srv.USER + ':' + srv.PASSWORD).encode()).decode()
        url = 'http://127.0.0.1:%d/remote.php/dav/files/%s%s' % (self.server.port, srv.USER, urllib.parse.quote(path))
        request = urllib.request.Request(url, method=method, headers=dict({'Authorization': 'Basic ' + auth}, **headers))
        with urllib.request.urlopen(request, timeout=60) as response:
            return response.status

    def trmnl(self, link):
        """
        Reads a shelf as the TRMNL plugin does: Rails' Hash.from_xml turns the feed into
        feed.entry[i].title, .author.name and .link[1].href, the cover, which is put after the
        scheme and the host of the polling URL.
        """
        status, body, headers = self.anonymous(self.local(link))
        self.assertEqual(200, status, body[:300])
        # TRMNL parses XML only under an XML content type
        self.assertRegex(headers['Content-Type'].split(';')[0], r'^application/.+\+xml$')
        feed = ET.fromstring(body)
        shown = []
        for entry in feed.findall(ATOM + 'entry'):
            authors = entry.findall(ATOM + 'author')
            # A second <author> would turn entry.author into a list without .name
            self.assertLessEqual(len(authors), 1)
            links = entry.findall(ATOM + 'link')
            self.assertEqual(2, len(links))
            self.assertEqual(THUMBNAIL, links[1].get('rel'))
            href = links[1].get('href')
            self.assertTrue(href.startswith('/'), href)
            self.assertNotIn('acquisition', ' '.join(l.get('rel') for l in links))
            shown.append((entry.findtext(ATOM + 'title'), authors[0].findtext(ATOM + 'name') if authors else '', href))
        return feed.findtext(ATOM + 'title'), shown

    # ---------------------------------------------------------------- tests

    def test_shelves(self):
        s = self.server
        ids = self.ids
        shelf = s.api('/api/shelves', {'name': '  Living   room ', 'ids': [ids['First Book']]})
        self.assertEqual(('Living room', 1, ''), (shelf['name'], shelf['count'], shelf['link']))
        number = shelf['id']
        self.assertIn('error', s.api('/api/shelves', {'name': 'LIVING ROOM'}, expect=400))
        self.assertIn('error', s.api('/api/shelves', {'name': ' '}, expect=400))
        self.assertEqual(2, s.api('/api/shelves/%d/books' % number, {'ids': [ids['Second Book'], ids['Plain <Book> & Co']]})['added'])
        self.assertEqual(0, s.api('/api/shelves/%d/books' % number, {'ids': [ids['First Book']]})['added'])
        self.assertEqual(['First Book', 'Second Book', 'Plain <Book> & Co'], self.titles(number))
        # Both files of the book
        book = s.api('/api/shelves/%d' % number)['books'][0]
        self.assertEqual(['epub', 'txt'], sorted(f['format'] for f in book['formats']))
        self.assertEqual([number], s.api('/api/books/%d' % ids['First Book'])['shelves'])
        self.assertEqual([], s.api('/api/books/%d' % ids['Not Shelved'])['shelves'])

        s.api('/api/shelves/%d/order' % number, {'ids': [ids['Plain <Book> & Co'], ids['First Book']]})
        self.assertEqual(['Plain <Book> & Co', 'First Book', 'Second Book'], self.titles(number))
        self.assertEqual('Front door', s.api('/api/shelves/%d' % number, {'name': 'Front door'}, 'PUT')['name'])
        other = s.api('/api/shelves', {'name': 'Another'})
        self.assertEqual(['Another', 'Front door'], [x['name'] for x in s.api('/api/shelves')['shelves']])
        self.assertIn('error', s.api('/api/shelves/%d' % other['id'], {'name': 'front door'}, 'PUT', expect=400))

        # In the catalog of the reader
        self.assertIn('Shelves', s.feed('/'))
        self.assertEqual(['Another', 'Front door'], s.feed('/shelves'))
        self.assertEqual(['Plain &lt;Book&gt; &amp; Co', 'First Book', 'Second Book'], s.feed('/shelves/%d' % number))
        status, body, _ = s.request('/shelves/%d' % number)
        self.assertIn(b'http://opds-spec.org/acquisition', body)
        self.assertEqual(401, self.anonymous(self.local('/index.php/apps/opds/shelves/%d' % number))[0])

    def test_link(self):
        s = self.server
        ids = self.ids
        shelf = s.api('/api/shelves', {'name': 'On the wall', 'ids': [ids['Second Book'], ids['Plain <Book> & Co'], ids['First Book']]})
        number = shelf['id']
        link = s.api('/api/shelves/%d/link' % number, {'public': True})['link']
        self.assertRegex(link, r'/apps/opds/shelf/[A-Za-z0-9]{32}$')
        self.assertEqual(link, s.api('/api/shelves/%d/link' % number, {'public': True})['link'])
        self.assertEqual(link, next(x['link'] for x in s.api('/api/shelves')['shelves'] if x['id'] == number))

        title, shown = self.trmnl(link)
        self.assertEqual('On the wall', title)
        self.assertEqual([('Second Book', 'Ben Writer, Cy Coauthor'), ('Plain <Book> & Co', 'Dee Doe'), ('First Book', 'Ann Author')],
                         [(t, a) for t, a, _ in shown])
        # Covers need no account either
        covers = []
        for _, _, href in shown:
            status, body, headers = self.anonymous('http://127.0.0.1:%d%s' % (s.port, href))
            self.assertEqual(200, status, href)
            covers.append((headers['Content-Type'].split(';')[0], body))
        self.assertEqual('image/jpeg', covers[0][0])
        self.assertEqual('image/svg+xml', covers[1][0])
        self.assertIn(b'Plain &lt;Book&gt; &amp;', covers[1][1])
        self.assertIn(b'Dee Doe', covers[1][1])
        ET.fromstring(covers[1][1])
        # Only books of the shelf, and nothing else of the library
        token = link.rsplit('/', 1)[1]
        for path in ['/shelf/%s/thumb/%d' % (token, ids['Not Shelved']), '/shelf/%s/cover/%d' % (token, ids['Not Shelved']),
                     '/shelf/%s/download/%d' % (token, ids['First Book']), '/shelf/' + token[:-1] + 'x', '/shelf/x',
                     '/cover/%d' % ids['First Book'], '/download/%d/x.epub' % ids['First Book']]:
            self.assertIn(self.anonymous(self.local('/index.php/apps/opds' + path))[0], (401, 404), path)

        # A book that is moved keeps its place
        self.dav('MKCOL', '/Books/new')
        for name in ['Ann Author - First Book.epub', 'Ann Author - First Book.txt']:
            self.dav('MOVE', '/Books/old/' + name, Destination='http://127.0.0.1:%d/remote.php/dav/files/%s%s'
                     % (s.port, srv.USER, urllib.parse.quote('/Books/new/' + name)))
        s.scan()
        self.assertEqual(['Second Book', 'Plain <Book> & Co', 'First Book'], [t for t, _, _ in self.trmnl(link)[1]])
        self.assertEqual(['Second Book', 'Plain <Book> & Co', 'First Book'], self.titles(number))

        # Taken off
        s.api('/api/shelves/%d/remove' % number, {'ids': [ids['Second Book']]})
        self.assertEqual(['Plain <Book> & Co', 'First Book'], [t for t, _, _ in self.trmnl(link)[1]])

        # A new link, no link, no shelf
        new = s.api('/api/shelves/%d/link' % number, {'public': True, 'renew': True})['link']
        self.assertNotEqual(link, new)
        self.assertEqual(404, self.anonymous(self.local(link))[0])
        self.assertEqual(2, len(self.trmnl(new)[1]))
        self.assertEqual('', s.api('/api/shelves/%d/link' % number, {'public': False})['link'])
        self.assertEqual(404, self.anonymous(self.local(new))[0])
        new = s.api('/api/shelves/%d/link' % number, {'public': True})['link']
        s.api('/api/shelves/%d' % number, method='DELETE')
        self.assertEqual(404, self.anonymous(self.local(new))[0])
        s.api('/api/shelves/%d' % number, expect=404)

    def test_deleted_user(self):
        s = self.server
        s.sh('env', 'OC_PASS=test-' + os.urandom(8).hex(), 'php', srv.WEB + '/occ', 'user:add', '--password-from-env', 'reader', user='www-data')
        s.sh('mkdir', '-p', srv.WEB + '/data/reader/files/Books')
        s.sh('cp', srv.FILES + '/Books/Eve Else - Not Shelved.epub', srv.WEB + '/data/reader/files/Books/')
        s.sh('chown', '-R', 'www-data:www-data', srv.WEB + '/data/reader')
        s.occ('files:scan', '-q', 'reader')
        s.occ('user:setting', 'reader', 'opds', 'root', '/Books')
        s.occ('opds:scan', 'reader')
        php = ("define('OC_CONSOLE', 1); require '/var/www/html/lib/base.php'; $s = \\OC::$server->get(\\OCA\\Opds\\Service\\Shelves::class);"
               "$b = \\OC::$server->get(\\OCA\\Opds\\Db\\BookRepository::class)->listWorks('reader', new \\OCA\\Opds\\Db\\BookFilter(), 'title', 'asc', 10, 0);"
               "$shelf = $s->create('reader', 'Theirs'); $s->add('reader', $shelf['id'], [$b['works'][0][0]->fileId]);"
               "echo $s->share('reader', $shelf['id'], true);")
        token = s.sh('php', '-r', php, user='www-data').strip().splitlines()[-1]
        link = '/index.php/apps/opds/shelf/' + token
        self.assertEqual([('Not Shelved', 'Eve Else')], [(t, a) for t, a, _ in self.trmnl(link)[1]])
        # Others cannot change it
        self.assertNotIn('Theirs', [x['name'] for x in s.api('/api/shelves')['shelves']])
        s.occ('user:disable', 'reader')
        self.assertEqual(404, self.anonymous(self.local(link))[0])
        s.occ('user:enable', 'reader')
        self.assertEqual(200, self.anonymous(self.local(link))[0])
        s.occ('user:delete', 'reader')
        self.assertEqual(404, self.anonymous(self.local(link))[0])
        count = s.sh('php', '-r', "define('OC_CONSOLE', 1); require '/var/www/html/lib/base.php'; $q = \\OC::$server->get(\\OCP\\IDBConnection::class)->getQueryBuilder();"
                     "echo count($q->select('id')->from('opds_shelves')->where($q->expr()->eq('user_id', $q->createNamedParameter('reader')))->executeQuery()->fetchAll());",
                     user='www-data').strip().splitlines()[-1]
        self.assertEqual('0', count)


if __name__ == '__main__':
    unittest.main(verbosity=2)
