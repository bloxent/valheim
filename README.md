# Valheim

Everything a Valheim server needs, on one page: name, password and world modifiers as a form, the join code, administrators and bans, worlds with a way back,
mods from Thunderstore, and restarts that wait until nobody is on.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The overview of a Valheim server: players, join code, world and day, and that nothing stands in the way](art/page.webp)

This is not an official tool. It has nothing to do with Iron Gate or Coffee Stain, the makers of the game, nor with Thunderstore.

## What you get

A page "Valheim" on every server that runs the game:

- **Overview.** Running or not, who is on, the join code to copy, version, world, day and the last save, and in sentences what stands in the way: a password
  the game refuses, a port the server does not have, a world that does not exist yet, a stop command that loses the last minutes, mods nothing loads.
- **Settings.** Name, password, world, public listing, crossplay, saving, backups, preset and the world modifiers: combat, death penalty, resources, raids,
  portals and four switches. You see every change before it is written, and earlier states can come back.
- **Players.** Who is on, and the three lists of the game: administrators, banned, permitted. With the names and IDs the log told, so that nobody has to look
  up numbers.
- **Worlds.** Copy, download, upload, put back, also from the backups the game makes itself, duplicate, rename, delete with a way back, and a new world with
  a seed of your own.
- **Mods.** BepInEx and mods from Thunderstore with everything they need, or a zip of your own. Switch, update, delete with a way back, the settings of mods
  as a form, and a list of what the players have to install too.
- **Restarts.** At fixed times, with a copy of the world, and if you like only once nobody is on.

In English, Arabic, German, French, Spanish, Russian and Chinese.

## Every feature in pictures

The server, the people and the mods in the pictures are made up.

### See how the server is doing

Who is on, the join code for crossplay, the world and its day. Below, in sentences, what stands in the way, with a button that leads there.

![Overview with players, the join code, the world and the state of the server](art/page.webp)

### Change the settings

Name, password, world, saving and backups, with limits and plain explanations. The password stays covered until you ask for a new one.

![Settings as a form with groups and explanations](art/settings.webp)

### Make the world easier or harder

A preset, and single modifiers over it. You see what was and what will be before anything is written, then choose: restart now, or let it count from the
next start.

![Dialog listing each changed setting with its new and its old value](art/changes.webp)

### Look after the players

Who is on and who was seen before. One click makes somebody an administrator, bans them or puts them on the list of the permitted.

![Players online, the three lists of the game and people the log has named](art/players.webp)

### Keep worlds safe

Every world with its size, its last save and the backups the game made, and below the copies made here. What you replace or delete becomes a copy too.

![Worlds with their actions, and the copies below](art/worlds.webp)

### Begin a new world

With a seed of your own, or with one the game picks. The world of now stays and can be chosen again.

![Dialog for a new world with its name and a seed](art/fresh.webp)

### Find and switch mods

From Thunderstore, with all they need, looked at before they are unpacked. Below is what the players have to install as well.

![Installed mods with switches, one of them lacking a mod it needs, and the search below](art/mods.webp)

### Restart when nobody is on

Fixed times with a copy of the world. The game cannot warn anybody, so the restart can wait until the last one has left.

![Planned restarts with times, days and waiting](art/plan.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The overview in Arabic, laid out from right to left"> <img src="art/phone.webp" width="26%" alt="The overview on a phone">

## Install

    blx install https://github.com/bloxent/valheim

You need Pterodactyl v2 and [blx](https://github.com/bloxent/bloxent). Without blx: take the `.blx` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the word in its menu from the package, so that one stays
English unless the extension [Languages](https://github.com/bloxent/languages) is installed.

The page shows itself where the start command names the program (`valheim_server`), where the egg is named after the game, or where the egg carries the
number of the server program at Steam (896660). If yours is none of these, name your eggs in the settings of the extension.

Mods need an egg whose start command loads BepInEx. The usual one is called "Valheim BepInEx". With the plain egg everything else works; the page says when
mods lie there and nothing loads them.

## What the game can and cannot do

The plain Valheim server takes no commands in its console and answers no questions. From that follow three things this page cannot give you, and says so:

- **No kick and no message from here.** An administrator can do it in the game: press F5 and type `kick Name` or `ban Name`. Some mods add a console to
  the server; this page does not use them.
- **No warning before a restart.** It can wait until nobody is on instead.
- **Everything about players comes from the log.** Who is on, the join code, the version and the day stand there once. The panel keeps only the last hundred
  lines, so the page remembers what it read, and if you switch it on it reads along every minute. The day is only written after a night that was slept through.
  When two people join in the same moment, the log does not say which ID belongs to which name; the page then leaves the ID out instead of guessing.

## How settings are written

The game has no settings file; it is told everything in its start command. The page reads that command and finds the variable of the egg behind each option.
It changes the variable, never the command, wherever there is one.

Most eggs have no variables for presets and modifiers. If yours has one for additional options, they go there. If not, the page writes them into the start
command of this one server: fixed words from a list, no free text, and only for people who may change the startup values. You can switch that off in the
settings. Whatever else stands in the command stays to the letter, and an option the page does not fully understand is shown as closed.

A modifier without a choice is not sent; the world then keeps what it has. To go back to the ordinary rules, choose the preset "Normal".

## Worlds

Since version 1.0 a world is a folder in `worlds_local`; before it was a pair of files, `.db` and `.fwl`. The page handles both. Nothing is copied over or
deleted at once: what was there moves aside first and is kept as a copy. If the machine of the server breaks off in the middle, everything goes back where
it was as soon as it answers, and until then nothing else is changed.

The world the game has open is never touched while it runs; the page offers a restart. A copy can be made while it runs; if the game saves in that moment,
the copy is made again.

The server program has no option for a seed. For a new world with a seed the page writes the small `.fwl` file the game reads it from, in the shape of before
1.0, which the game takes over as it does with old worlds.

## Outside calls

None by itself. When you open the search for mods, look for newer versions or install something, the panel asks `thunderstore.io`, and the machine of the
server fetches the file from `gcdn.thunderstore.io` or `ccdn.thunderstore.io`. Everything is fetched before the game is stopped. Only https, only these hosts, each step of a redirect checked the same way,
never an address inside a private network. No key and no name is sent.

## Settings

Admin, Extensions, Valheim:

| Setting | At the start | |
| --- | --- | --- |
| Eggs of the game | empty | Empty: recognised by themselves |
| World modifiers without a variable of their own | on | Off: only where the egg has a variable for them |
| Safety copies kept | 10 | Copies made before restarts. Those made by hand and deleted worlds are never cleared away |

## Rights

| Right | |
| --- | --- |
| `ext.valheim.view` | See the page, the overview and the plans |
| `ext.valheim.settings` | See and change the settings and the world modifiers |
| `ext.valheim.players` | See players with their IDs, ban, change the list of the permitted |
| `ext.valheim.admins` | Name administrators of the game and take their rights away |
| `ext.valheim.worlds` | Copy, download, upload, put back, rename, choose, begin and delete worlds |
| `ext.valheim.mods` | Add, switch, set up and delete mods. They can do anything the server can do |
| `ext.valheim.restart` | Restart and plan restarts |

All are off for helpers until you give them. On top of these a person needs the rights of the panel for what is touched: files, power, and startup for the
settings. Planned work checks all of them again before it does anything.

## With Plans and Zrzur Bot

`plans.json`: limits for the number of copies made by hand, and whether mods may be added. Without Plans, no limits.

With the extension Zrzur Bot, people can hear when a planned restart did not happen.

## What was not tried

This version was tested on a real panel and a real node, but **with a pretended game**: a small program that takes the same start options, keeps worlds in the
same files and writes the lines logs of real servers show. It never ran beside the real server program. So look twice the first time, and tell us what is off.

What it rests on, and how sure that is:

- The start options, presets and modifiers come from Iron Gate's own guide to dedicated servers.
- The lines of the log, the shape of worlds since 1.0 and the rule about passwords come from logs, tools and guides of others, not from the makers. After an
  update of the game the page may know less for a while; it then says "not known" and changes nothing.
- The file for a seed equals, byte for byte, one of a real old world that others published. That a server of today begins a world from it was not tried.
- Mods and BepInEx were fetched from Thunderstore for real; that they run in the game was not tried.

Also not tried: real players, crossplay, very large worlds, the Windows program, eggs with a start script of their own. If the start command only calls a
script, calls the game twice, or calls it inside a text for another shell, the page leaves the options closed. A server without a password is let through
only when it is not in the public list; guides disagree on whether the plain game starts that way.

## What this page does not do

- **Stop a server that will not stop.** After ten minutes it gives up and says so. It never kills the game, so that the world stays whole.
- **Change the port.** The page, the panel and the game would look in different places.
- **Follow a log file.** With `-logfile` the game writes nothing to the console, and the page says that it cannot see who is on.

## Remove it

    blx remove valheim

Removing it clears its tables in the panel's database: planned restarts, the names read from the log, earlier settings and the list of past work. If you
switched it off first, they stay, for the next time you install it.

The game, its settings, worlds and mods stay as they are. The folder `.valheim` in the server's files stays too, with copies, earlier lists, and the mods
you switched off or deleted. Delete it when you no longer need them.

## Tests

    bash tests/run.sh <panel>        page, units, then every route on a real panel and node with a pretended game

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com/), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
