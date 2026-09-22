"""
Generates database/fix-primary-key-comments.sql.

The text-key migration commented all 24 generated primary keys as

    Primary key (auto-generated when left empty). Format ARE-01

which reads as though the key is out of your hands. It is not: the key is
yours to type, and is only filled in for you when you leave it blank. The
parenthesis was more confusing than it was worth, so it comes out and the
rest of the comment stays exactly as it was.

Reads the LIVE schema, not a dump, so the definition each statement
re-states is the one actually in the database. MySQL has no
"COMMENT ON COLUMN"; MODIFY COLUMN restates the whole column, and
re-typing a definition by hand is how a varchar(12) quietly becomes a
varchar(10).

    python database/generate-primary-key-comments.py <schema.sql> <out.sql>
"""
import io, re, sys, os

SRC = sys.argv[1]
OUT = sys.argv[2]

DROP = ' (auto-generated when left empty)'

txt = io.open(SRC, encoding='utf-8', errors='replace').read()
lines = txt.split('\n')

# A dump writes views out twice: once as a placeholder CREATE TABLE and
# once as the real CREATE VIEW. A view's column comments are a snapshot
# taken from its base columns when it was created, so they cannot be
# ALTERed -- rebuild-views.sql refreshes them instead.
views = set(re.findall(r'VIEW `(\w+)`', txt))


def strip_comment(definition):
    """Return (definition without its COMMENT clause, the comment text).

    Scans rather than matching a regex, because a comment may contain a
    doubled quote -- 'CEB''s own area numbering' -- and a greedy pattern
    would run past the end of it.
    """
    at = definition.find(" COMMENT '")
    if at < 0:
        return definition, None

    i = at + len(" COMMENT '")
    while i < len(definition):
        if definition[i] != "'":
            i += 1
        elif definition[i:i + 2] == "''":   # an escaped quote, not the end
            i += 2
        else:
            break
    return definition[:at] + definition[i + 1:], definition[at + 10:i]


out = ["""-- =====================================================================
-- Primary key comments: drop "(auto-generated when left empty)"
--
-- Leaves every other column comment untouched. The format note stays,
-- so a key still says what it should look like:
--
--     before   Primary key (auto-generated when left empty). Format ARE-01
--     after    Primary key. Format ARE-01
--
-- Nothing about how keys work changes -- this is wording only. You could
-- always type a key yourself; leaving it blank is what asks the
-- application to allocate one. See docs/data-dictionary.md.
--
-- HOW TO RUN
--   phpMyAdmin -> ceb_uva_ams -> Import -> this file
--   or:  mysql -u root ceb_uva_ams < database/fix-primary-key-comments.sql
--
-- Then re-run database/rebuild-views.sql: a view keeps the comments its
-- base columns had on the day it was created, so the old wording lingers
-- in the views until they are recreated.
--
-- Safe to run more than once.
-- =====================================================================

"""]

count = 0
i = 0
while i < len(lines):
    m = re.match(r'CREATE TABLE `(\w+)` \($', lines[i])
    if not m:
        i += 1
        continue

    table, j = m.group(1), i + 1
    while j < len(lines) and not lines[j].startswith(')'):
        line = lines[j].rstrip().rstrip(',')
        c = re.match(r'\s*`(\w+)` (.+)$', line)
        if c and table not in views:
            col, definition = c.group(1), c.group(2)
            body, comment = strip_comment(definition)

            if comment and DROP in comment.replace("''", "'"):
                fixed = comment.replace(DROP, '')
                # MariaDB fixes the clause order: COMMENT goes BEFORE an
                # inline CHECK, never after it.
                check = re.search(r'\s+CHECK \(.*\)$', body)
                if check:
                    body = (f'{body[:check.start()]} '
                            f"COMMENT '{fixed}'{check.group(0)}")
                else:
                    body = f"{body} COMMENT '{fixed}'"

                out.append(
                    f'ALTER TABLE `{table}` MODIFY COLUMN `{col}` {body};\n'
                )
                count += 1
        j += 1
    i = j + 1

io.open(OUT, 'w', encoding='utf-8', newline='\n').write(''.join(out))
print(f'wrote {OUT}')
print(f'{count} primary key comments rewritten')
