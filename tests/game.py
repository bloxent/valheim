"""A pretended Valheim server: its start options, the worlds it keeps and the lines of its log, as guides and logs of others show them.

It is not the game and holds nothing of it. What it should say next lies in the file "say", a file "save" makes it save, "slow" makes it take that many
seconds to stop. booted.json tells what it was started with.
"""
import json
import os
import signal
import sys
import time

HOME = '.config/unity3d/IronGate/Valheim'


def out(text):
    print(time.strftime('%m/%d/%Y %H:%M:%S: ') + text, flush=True)


def write(path, text):
    os.makedirs(os.path.dirname(path) or '.', exist_ok=True)
    with open(path, 'w', encoding='utf-8') as file:
        file.write(text)


with open('/tmp/game.pid', 'w', encoding='utf-8') as pid:
    pid.write(str(os.getpid()))
stopping = []
signal.signal(signal.SIGINT, lambda *_: stopping.append(1))

said, modifiers, keys = {}, {}, []
words = sys.argv[1:]
while words:
    word = words.pop(0)
    if word == '-modifier':
        kind = words.pop(0)
        modifiers[kind] = words.pop(0)
    elif word == '-setkey':
        keys.append(words.pop(0))
    elif word in ('-crossplay', '-nographics', '-batchmode'):
        said[word[1:]] = True
    elif word.startswith('-') and words and not words[0].startswith('-'):
        said[word[1:]] = words.pop(0)
world = said.get('world') or 'Dedicated'
folder = (said.get('savedir') or HOME) + '/worlds_local'
plugins = sorted(os.listdir('BepInEx/plugins')) if os.path.isdir('BepInEx/plugins') else []
write('booted.json', json.dumps({'name': said.get('name'), 'world': world, 'crossplay': 'crossplay' in said, 'preset': said.get('preset'), 'modifiers': modifiers, 'keys': keys,
                                 'saveinterval': said.get('saveinterval'), 'public': said.get('public'), 'length': len(said.get('password') or ''), 'plugins': plugins}))


def save():
    text = 'saved %.4f' % time.time()
    if os.path.isfile('%s/%s.fwl' % (folder, world)):
        write('%s/%s.db' % (folder, world), text)
    else:
        for end in ('fwl2', 'db2', 'chunks', 'ok'):
            write('%s/%s/_main.1.%s' % (folder, world, end), text if end == 'db2' else end)
        write('%s/%s/00_00__a_b.chunk' % (folder, world), 'chunk' * 300)
    out('World saved ( 120ms )')


out('Valheim version: 1.0.12 (network version 40)')
if not os.path.exists('%s/%s' % (folder, world)) and not os.path.isfile('%s/%s.fwl' % (folder, world)):
    save()
out('Load world: %s (%s)' % (world, world))
out('Game server connected')
if 'crossplay' in said:
    out('Session "%s" registered with join code 123456' % said.get('name'))
while not stopping:
    time.sleep(0.2)
    if os.path.exists('say'):
        with open('say', encoding='utf-8') as file:
            text = file.read()
        os.remove('say')
        for line in text.split('\n'):
            print(line, flush=True)
    if os.path.exists('save'):
        os.remove('save')
        save()
if os.path.exists('slow'):
    with open('slow', encoding='utf-8') as file:
        time.sleep(float(file.read() or 0))
save()
out('Net scene destroyed')
