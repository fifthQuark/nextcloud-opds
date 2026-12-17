"""A Calibre library with varied books, and searches to compare the app with Calibre on."""
import datetime
import json
import os
import subprocess

# title, authors, other fields given to set_metadata, custom fields, formats
BOOKS = [
    ('The Hobbit', 'J. R. R. Tolkien', {'tags': 'Fantasy,Classic', 'series': 'Middle-earth', 'series_index': '1', 'publisher': 'Allen & Unwin',
                                        'pubdate': '1937-09-21', 'rating': '10', 'languages': 'eng', 'identifiers': 'isbn:9780261102217',
                                        'comments': '<p>A <b>hobbit</b> goes on an adventure</p>'},
     {'read': 'yes', 'genre': 'Fantasy,Adventure', 'shelf': 'A', 'pages': '310', 'price': '9.5', 'when': '2020-01-05', 'stars': '9',
      'cycle': 'Legendarium', 'cycle_index': '2', 'mood': 'cosy', 'notes': '<p>Re-read every winter</p>'}, ['epub', 'pdf'], 900),
    ('The Fellowship of the Ring', 'J. R. R. Tolkien', {'tags': 'Fantasy', 'series': 'Middle-earth', 'series_index': '2', 'pubdate': '1954-07-29',
                                                        'rating': '8', 'languages': 'eng', 'publisher': 'Allen & Unwin'},
     {'read': 'no', 'genre': 'Fantasy', 'pages': '423', 'cycle': 'Legendarium', 'cycle_index': '3'}, ['epub'], 800),
    ('Der Process', 'Franz Kafka', {'tags': 'Fiction.Classic,German', 'pubdate': '1925-04-26', 'rating': '6', 'languages': 'deu',
                                    'publisher': 'Die Schmiede'}, {'shelf': 'B', 'mood': 'dark', 'when': '2021-07-15'}, ['azw3'], 700),
    ('Ébène', 'Ryszard Kapuściński', {'tags': 'Travel,Non-fiction', 'languages': 'pol,fra', 'identifiers': 'goodreads:123',
                                       'pubdate': '1998-03-01'}, {'genre': 'Reportage', 'price': '12'}, ['epub'], 600),
    ('Dune', 'Frank Herbert', {'tags': 'Science Fiction', 'series': 'Dune', 'series_index': '1', 'rating': '9', 'pubdate': '1965-08-01',
                               'languages': 'eng', 'identifiers': 'isbn:9780441013593,amazon:B00B7NPRY8'},
     {'read': 'yes', 'genre': 'SF,Classic', 'pages': '612', 'stars': '7'}, ['epub', 'mobi'], 30),
    ('Children of Dune', 'Frank Herbert', {'tags': 'Science Fiction', 'series': 'Dune', 'series_index': '3', 'rating': '4', 'languages': 'eng'},
     {'genre': 'SF'}, ['epub'], 20),
    ('Notes', '', {}, {}, [], 10),
    ("Harry Potter and the Philosopher's Stone", 'J.K. Rowling', {'tags': 'Fantasy,Children', 'series': 'Harry Potter', 'series_index': '1',
                                                                  'pubdate': '1997-06-26', 'rating': '10', 'identifiers': 'isbn:9780747532699',
                                                                  'publisher': 'Bloomsbury'},
     {'read': 'yes', 'genre': 'Fantasy,Children', 'stars': '10', 'mood': 'cosy'}, ['epub', 'pdf'], 5),
    ('C++ Primer', 'Stanley B. Lippman & Josée Lajoie', {'tags': 'Programming', 'publisher': 'Addison-Wesley', 'pubdate': '2012-08-06',
                                                          'comments': 'The C++11 standard, explained.'}, {'price': '45.99', 'pages': '976'}, ['pdf'], 3),
    ('1984', 'George Orwell', {'tags': 'Fiction.Dystopia', 'rating': '10', 'pubdate': '1949-06-08', 'languages': 'eng'},
     {'read': 'no', 'shelf': 'A', 'notes': 'Big Brother'}, ['epub'], 2),
    ('Snow Crash', 'Neal Stephenson', {'tags': 'Science Fiction,Cyberpunk', 'languages': 'eng', 'pubdate': '1992-06-01'},
     {'genre': 'SF,Cyberpunk', 'cycle': 'Metaverse'}, ['epub', 'azw3'], 1),
    ('Œuvres complètes', 'Arthur Rimbaud', {'tags': 'Poetry', 'languages': 'fra', 'pubdate': '1895-01-01', 'rating': '2'},
     {'mood': 'Dark'}, ['pdf'], 0),
]

COLUMNS = [('read', 'Read', 'bool', []), ('genre', 'Genre', 'text', ['--is-multiple']), ('shelf', 'Shelf', 'enumeration', ['--display', '{"enum_values": ["A", "B"]}']),
           ('pages', 'Pages', 'int', []), ('price', 'Price', 'float', []), ('when', 'When', 'datetime', []), ('notes', 'Notes', 'comments', []),
           ('stars', 'Stars', 'rating', ['--display', '{"allow_half_stars": true}']), ('cycle', 'Cycle', 'series', []), ('mood', 'Mood', 'text', [])]

PREFS = {
    'grouped_search_terms': {'people': ['authors', 'publisher']},
    'user_categories': {'Favourites': [['Dune', 'series', 0], ['Poetry', 'tags', 0]]},
}

# Searches that Calibre and the app must answer alike
QUERIES = [
    'tolkien', 'Tolkien', 'authors:tolkien', 'author:"=J. R. R. Tolkien"', 'authors:=tolkien', 'author:jrr', 'title:dune', 'title:=dune',
    'title:~^the', 'title:"~^The F"', 'title:^ebene', 'title:ebene', 'title:"oeuvres"', 'title:~(?i)harry', 'harry potter', '"harry potter"',
    'tags:fantasy', 'tags:=fantasy', 'tags:"=Science Fiction"', 'tags:=.fiction', 'tags:..classic', 'tags:=.fiction.classic', 'tags:fiction',
    'tags:true', 'tags:false', 'not tags:fantasy', 'tags:fantasy and not series:"harry"', 'tags:fantasy or tags:poetry', 'tags:fantasy tags:classic',
    '(tags:fantasy or tags:"science fiction") and rating:>4', 'tags:#>1', 'tags:#=0', 'authors:#>=2', 'formats:#>1', 'identifiers:#=2',
    'series:dune', 'series:=dune', 'series:true', 'series:false', 'series_index:>1', 'series_index:1', 'series_index:<=2',
    'publisher:unwin', 'publisher:"allen & unwin"', 'publisher:false', 'people:bloomsbury', 'people:herbert', 'people:false',
    'rating:5', 'rating:>3', 'rating:<3', 'rating:>=4', 'rating:!=5', 'rating:true', 'rating:false', 'rating:4.5', 'rating:=2',
    'pubdate:1965', 'pubdate:>1950', 'pubdate:<1950-01-01', 'pubdate:>=1997-06', 'pubdate:1937-09-21', 'pubdate:!=1965', 'pubdate:false', 'pubdate:true',
    'date:today', 'date:>2daysago', 'date:<10daysago', 'date:>=100daysago', 'date:thismonth', 'date:true', 'date:yesterday',
    'formats:epub', 'formats:=pdf', 'formats:azw', 'formats:false', 'formats:true', 'format:mobi',
    'languages:eng', 'languages:english', 'languages:fr', 'languages:=deu', 'languages:false', 'language:polish',
    'identifiers:isbn:', 'identifiers:isbn:true', 'identifiers:=isbn:9780441013593', 'identifiers:goodreads:true', 'identifiers:false',
    'identifiers:true', 'identifiers:amazon:', 'isbn:9780747532699', 'isbn:978', 'identifiers:=isbn:', 'identifiers:~^isbn$:~^978',
    'comments:hobbit', 'comments:"c++11"', 'comments:true', 'comments:false', 'comment:<b>',
    'cover:false', 'cover:true', 'size:>500', 'size:<1k', 'size:false', 'id:3', 'id:>10', 'id:<=2',
    '#read:yes', '#read:no', '#read:true', '#read:false', '#read:_empty', '#read:checked', '#read:unchecked',
    '#genre:fantasy', '#genre:=sf', '#genre:true', '#genre:false', '#genre:#>1', '#shelf:a', '#shelf:=B', '#shelf:false',
    '#pages:>500', '#pages:<400', '#pages:true', '#pages:false', '#pages:310', '#price:>10', '#price:9.5', '#price:false',
    '#when:2020', '#when:>2020-06', '#when:false', '#notes:winter', '#notes:false', '#stars:4.5', '#stars:>4', '#stars:3.5', '#stars:false', '#stars:true',
    '#cycle:legend', '#cycle:=metaverse', '#cycle:false', '#cycle_index:>2', '#cycle_index:1', '#mood:cosy', '#mood:=dark', '#mood:~^D',
    'all:fantasy', 'fantasy', 'dark', '1', '5', '9.5', 'eng', 'isbn', 'true', '=dune', '~^C', 'b00b7', 'c++', 'kapuscinski', 'Œuvres',
    '@favourites:true', '@favourites:false', 'not (tags:fantasy or tags:"science fiction")', 'title:the and not title:ring',
    'tags:"fantasy" or not rating:true', 'uuid:false', 'author_sort:herbert', 'title_sort:hobbit', 'sort:"hobbit, the"',
    'search:fav', 'vl:Tolkien', 'vl:Tolkien and rating:>4', 'search:"=rated"', 'not vl:Tolkien',
]

# Calibre 4 searches these the old way: punctuation counts in "contains", and ^ and .. are not known
SINCE_CALIBRE_5 = {'author:jrr', 'title:^ebene', 'tags:..classic'}

SAVED = {'fav': 'rating:>=4 and tags:fantasy', 'rated': 'rating:true', 'loop': 'search:loop'}
VIRTUAL = {'Tolkien': 'authors:tolkien', 'Science fiction': 'tags:"=Science Fiction" or #genre:=sf', 'Recent': 'date:>3daysago',
           'Broken': 'template:"{title}#@#:t:dune"', 'Loop': 'vl:Loop', 'Unread fantasy': 'vl:Tolkien and not #read:true'}

# What only Calibre itself can search
UNSUPPORTED = ['template:"{title}#@#:t:dune"', 'marked:true', 'ondevice:true', 'series_sort:dune']


def build(calibre, library, workdir):
    """Makes the library; returns the ids of the books in the order of BOOKS."""
    os.makedirs(library, exist_ok=True)
    for label, name, kind, extra in COLUMNS:
        calibre.db(library, 'add_custom_column', *extra, label, name, kind)
    ids = []
    now = datetime.datetime.now(datetime.timezone.utc)
    for i, (title, authors, fields, custom, formats, days) in enumerate(BOOKS):
        args = ['add', '--empty', '--title', title]
        if authors:
            args += ['--authors', authors]
        out = calibre.db(library, *args)
        book = int(out.strip().rsplit(':', 1)[1].split(',')[0])
        ids.append(book)
        values = dict(fields)
        values['timestamp'] = (now - datetime.timedelta(days=days)).strftime('%Y-%m-%dT%H:%M:%S+00:00')
        for key, value in custom.items():
            if key.endswith('_index'):
                continue
            value = value + ('[' + custom[key + '_index'] + ']' if key + '_index' in custom else '')
            values['#' + key] = value
        args = []
        for key, value in values.items():
            args += ['--field', '%s:%s' % (key, value)]
        calibre.db(library, 'set_metadata', *args, str(book))
        for j, fmt in enumerate(formats):
            path = os.path.join(workdir, '%d-%d.%s' % (i, j, fmt))
            with open(path, 'wb') as f:
                f.write(b'x' * (100 * (i + 1) + j))
            calibre.db(library, 'add_format', str(book), path)
    for name, query in SAVED.items():
        calibre.db(library, 'saved_searches', 'add', name, query)
    prefs = dict(PREFS, virtual_libraries=VIRTUAL)
    calibre.tool('calibre-debug', '-c', 'from calibre.library import db; import json; d = db(%r).new_api\n'
                 'for k, v in json.loads(%r).items(): d.set_pref(k, v)' % (library, json.dumps(prefs)))
    return ids


def calibre_search(calibre, library, query):
    """Ids Calibre finds, or None when it refuses the search."""
    path = os.path.join(calibre.directory, 'calibredb') if calibre.directory else 'calibredb'
    result = subprocess.run([path, 'search', '--limit', '100000', '--with-library', library, query], env=calibre.env,
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE, universal_newlines=True, encoding='utf-8')
    out = result.stdout.strip()
    if result.returncode != 0 or not out:
        # Calibre says so when nothing matches; anything else is an error
        return [] if 'No books matching' in result.stderr else None
    return sorted(int(part) for part in out.split(','))


def calibre_answers(calibre, library, queries, virtual, path):
    """What Calibre finds for each query and virtual library, None where it refuses; one run of Calibre for all."""
    with open(path, 'w') as f:
        json.dump({'queries': queries, 'virtual': virtual}, f)
    # Also Python 2, for Calibre 4
    code = ('import json\nfrom calibre.library import db\nd = db(%r).new_api\nwork = json.load(open(%r))\nout = {"queries": {}, "virtual": {}}\n'
            'for q in work["queries"]:\n'
            '    try:\n        out["queries"][q] = sorted(d.search(q))\n    except Exception:\n        out["queries"][q] = None\n'
            'for name in work["virtual"]:\n'
            '    try:\n        out["virtual"][name] = sorted(d.books_in_virtual_library(name))\n    except Exception:\n        out["virtual"][name] = None\n'
            'print("@@" + json.dumps(out))\n') % (library, path)
    out = calibre.tool('calibre-debug', '-c', code)
    return json.loads(out.split('@@', 1)[1])
