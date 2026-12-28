import { PageHeading, ServerContentBlock, Spinner, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, type ComponentType } from 'react';
import { useAddress } from './address';
import { Now } from './Changing';
import { Mods } from './Mods';
import { Overview } from './Overview';
import { Plan } from './Plan';
import { Players } from './Players';
import { Settings } from './Settings';
import { Credit } from './ui';
import { useWords } from './words';
import { Worlds } from './Worlds';

export type Go = (part: string, instead?: boolean) => void;

const parts: Record<string, ComponentType<{ go: Go; open: string[] }>> = { overview: Overview, settings: Settings, players: Players, worlds: Worlds, mods: Mods, plan: Plan };

export default function Page() {
    const { t, silent, dir } = useWords();
    const list = useServerPermission('file.read');
    const content = useServerPermission('file.read-content');
    const reads = list && content;
    const startup = useServerPermission('startup.read');
    const settings = useServerPermission('ext.valheim.settings');
    const players = useServerPermission('ext.valheim.players');
    const worlds = useServerPermission('ext.valheim.worlds');
    const mods = useServerPermission('ext.valheim.mods');
    const restart = useServerPermission('ext.valheim.restart');
    const open = ['overview', startup && settings && 'settings', players && 'players', reads && worlds && 'worlds', reads && mods && 'mods', restart && 'plan'].filter((one) => typeof one === 'string');
    const [chosen, go] = useAddress();
    const part = open.includes(chosen) ? chosen : 'overview';
    const Part = parts[part]!;
    // On a phone the tabs scroll sideways.
    useEffect(() => {
        document.getElementById(`valh-tab-${part}`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [part, silent]);

    // On a slow panel the words take a while. The sign says that something comes.
    if (silent) return <div className='valh-waiting'><Spinner /></div>;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='valh-page'>
                <PageHeading title={t('title')} description={t('about')} />
                <div role='tablist' data-game-parts aria-label={t('title')} className='valh-tabs'>
                    {open.map((one, n) => (
                        <button
                            key={one}
                            type='button'
                            role='tab'
                            id={`valh-tab-${one}`}
                            aria-selected={part === one}
                            aria-controls='valh-part'
                            tabIndex={part === one ? 0 : -1}
                            className='valh-tab'
                            onClick={() => go(one)}
                            onKeyDown={(event) => {
                                const right = getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1;
                                const step = event.key === 'ArrowRight' ? right : event.key === 'ArrowLeft' ? -right : 0;
                                if (!step) return;
                                const next = open[(n + step + open.length) % open.length]!;
                                go(next, true);
                                document.getElementById(`valh-tab-${next}`)?.focus();
                            }}
                        >
                            {t(`tabs.${one}`)}
                        </button>
                    ))}
                </div>
                <Now />
                <div role='tabpanel' id='valh-part' aria-labelledby={`valh-tab-${part}`} key={part} className='valh-part'>
                    <Part go={go} open={open} />
                </div>
                <Credit />
            </div>
        </ServerContentBlock>
    );
}
