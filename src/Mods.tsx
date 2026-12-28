import { Alert, Button, Card, CopyOnClick, Switch, toast, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useChange, useRead, type Mod, type Mods as Data, type News } from './api';
import { Arrivals } from './Arrivals';
import { Change } from './Changing';
import { Config } from './Config';
import { Store, Take, type Which } from './Store';
import { newsOf } from './here';
import { Ask, Dot, Name, Pending, Quiet, Row, Small } from './ui';
import { ago, exactly, listed, size, useWords } from './words';

const LOADER: Which = { owner: 'denikson', name: 'BepInExPack_Valheim' };
const plain = (name: string) => name.replaceAll('_', ' ');

export function Mods() {
    const { t, locale, problem } = useWords();
    const updates = useServerPermission('file.update');
    const creates = useServerPermission('file.create');
    const all = [creates, useServerPermission('file.delete'), useServerPermission('file.archive'), updates].every(Boolean);
    const query = useRead<Data>('mods', 'mods');
    const [turned, setTurned] = useState<string[]>([]);
    const [review, setReview] = useState(false);
    const [drop, setDrop] = useState<Mod | null>(null);
    const [which, setWhich] = useState<Which | null>(null);
    const [file, setFile] = useState<string | null>(null);
    const [replace, setReplace] = useState(false);
    const [last, setLast] = useState<{ act: 'forget' | 'clear'; id?: string; name: string } | null>(null);
    const [config, setConfig] = useState<string | null>(null);
    const [news, setNews] = useState<News | null>(null);
    const gone = useChange<unknown, { act: string; id?: string; name: string }>((api, what) => api.send('post', 'mods/gone', what), (_, what) => { toast.success(t(what.act === 'back' ? 'mods.is_back' : 'worlds.gone')); setLast(null); });
    const look = useChange<News>((api) => api.get('store/news'), (data) => { setNews(data); toast.success(t(data.news.some((one) => one.newer) ? 'mods.some_newer' : 'mods.none_newer')); });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={query.refetch} />;
    if (config !== null) return <Config file={config} onClose={() => setConfig(null)} />;
    const changed = turned.filter((id) => data.mods.some((one) => one.id === id));
    const on = data.mods.filter((one) => one.on);
    const have = new Set(on.map((one) => one.folder));
    // "Owner-Name-1.2.3" without its version. The loader has its own card.
    const missing = (one: Mod) => one.needs.map((need) => need.replace(/-\d+\.\d+\.\d+$/, '')).filter((need) => need !== `${LOADER.owner}-${LOADER.name}` && !have.has(need));
    const fresh = (id: string, now: string | null) => news && newsOf(news.news, id, now);
    const theirs = on.filter((one) => one.sides !== 'server');
    const text = theirs.map((one) => `${one.owner ? `${one.owner}-` : ''}${one.name}${one.version ? ` ${one.version}` : ''}`).join('\n');
    return (
        <div className='valh-stack'>
            {!data.open && <Quiet>{t('stops.plan')}</Quiet>}
            {data.loader.there && !data.loads && <Alert type='warning'>{t('mods.not_loaded')}</Alert>}
            <Card title={t('mods.loader')}>
                <Quiet>{t('mods.loader_about')}</Quiet>
                <ul className='valh-rows'>
                    <Row tone={data.loader.there ? (data.loads ? 'good' : 'bad') : 'off'} title={<bdi dir='ltr'>BepInEx</bdi>} about={listed([t(data.loader.there ? 'mods.loader_there' : 'mods.loader_none'), ...(data.loader.version ? [data.loader.version] : [])], locale)}>
                        {all && data.open && <Small onClick={() => setWhich(LOADER)}>{t(!data.loader.there ? 'store.take' : fresh('loader', data.loader.version)?.newer ? 'mods.update' : 'mods.again')}</Small>}
                    </Row>
                </ul>
                {!data.loads && <Quiet>{t('mods.start_command')}</Quiet>}
            </Card>

            <Card title={t('mods.title')}>
                <Quiet>{t('mods.about')}</Quiet>
                {data.mods.length === 0 ? <Quiet>{t('mods.empty')}</Quiet> : (
                    <ul className='valh-rows'>
                        {data.mods.map((one) => {
                            const is = one.on !== changed.includes(one.id);
                            const new_ = fresh(one.id, one.version);
                            const without = one.on ? missing(one) : [];
                            return (
                                <Row key={one.id} title={<><Name>{plain(one.name)}</Name>{one.version && <span className='valh-tag'><bdi dir='ltr'>{one.version}</bdi></span>}{new_?.newer && <span className='valh-tag'><Dot tone='warn' />{t('mods.newer', { name: new_.version })}</span>}{new_?.old && <span className='valh-tag'>{t('mods.old')}</span>}</>} about={<>{one.about && <><Name>{one.about}</Name><br /></>}{listed([...(one.owner ? [one.owner] : []), t(`sides.${one.sides ?? 'unknown'}`)], locale)}{without.length > 0 && <><br /><span className='valh-wrong'>{t('mods.missing', { name: listed(without.map((need) => plain(need.split('-')[1]!)), locale) })}</span></>}</>}>
                                    <Switch checked={is} disabled={!updates || !creates || (!data.open && !one.on)} onChange={() => setTurned(changed.includes(one.id) ? changed.filter((id) => id !== one.id) : [...changed, one.id])} label={t(is ? 'on' : 'off')} />
                                    {all && data.open && new_?.newer && <Small onClick={() => setWhich(new_)}>{t('mods.update')}</Small>}
                                    {all && <Small onClick={() => setDrop(one)}>{t('delete')}</Small>}
                                </Row>
                            );
                        })}
                    </ul>
                )}
                {(data.mods.length > 0 || data.loader.version) && <Button isSecondary color='grey' className='valh-text' isLoading={look.isPending} onClick={() => look.mutate()}>{t('mods.look')}</Button>}
                {!!look.error && <p role='alert' className='valh-wrong'>{problem(look.error)}</p>}
                {!!news?.missed && <Quiet>{t('mods.missed', { count: news.missed })}</Quiet>}
            </Card>

            {all && data.open && <Store mods={data.mods} onTake={setWhich} />}

            {on.length > 0 && (
                <Card title={t('mods.players')}>
                    <Quiet>{t('mods.players_about')}</Quiet>
                    {theirs.length === 0 ? <Quiet>{t('mods.players_none')}</Quiet> : (
                        <>
                            <pre dir='ltr' className='valh-answer'>{text}</pre>
                            <CopyOnClick text={text} showInNotification={false}><Button isSecondary color='grey' className='valh-text'>{t('mods.players_copy')}</Button></CopyOnClick>
                        </>
                    )}
                </Card>
            )}

            {data.configs.length > 0 && (
                <Card title={t('config.title')}>
                    <Quiet>{t('config.title_about')}</Quiet>
                    <ul className='valh-rows'>
                        {data.configs.map((one) => <Row key={one.file} title={<bdi dir='ltr'>{one.file}</bdi>} about={listed([size(one.size, locale), ago(one.changed, locale)], locale)}><Small onClick={() => setConfig(one.file)}>{t('config.open')}</Small></Row>)}
                    </ul>
                </Card>
            )}

            {all && data.open && (
                <Card title={t('mods.add')}>
                    <Quiet>{t('mods.add_about')}</Quiet>
                    <Arrivals what='mods' list={data.arrivals} folder={data.folder}>
                        {(one) => (
                            <>
                                <Small onClick={() => { setReplace(false); setFile(one.name); }}>{t('mods.take')}</Small>
                                <Small onClick={() => { gone.reset(); setLast({ act: 'clear', name: one.name }); }}>{t('delete')}</Small>
                            </>
                        )}
                    </Arrivals>
                </Card>
            )}

            {data.gone.length > 0 && (
                <Card title={t('mods.gone')}>
                    <Quiet>{t('mods.gone_about')}</Quiet>
                    <ul className='valh-rows'>
                        {data.gone.map((one) => (
                            <Row key={`${one.id}/${one.name}`} title={<Name>{one.name}</Name>} about={exactly(one.at, locale)}>
                                {all && <Small disabled={gone.isPending || !data.open} onClick={() => gone.mutate({ act: 'back', id: one.id, name: one.name })}>{t('worlds.bring')}</Small>}
                                {all && <Small onClick={() => { gone.reset(); setLast({ act: 'forget', id: one.id, name: one.name }); }}>{t('mods.forget')}</Small>}
                            </Row>
                        ))}
                    </ul>
                    {!!gone.error && !last && <p role='alert' className='valh-wrong'>{problem(gone.error)}</p>}
                </Card>
            )}

            {changed.length > 0 && (
                <div className='valh-save'>
                    <span>{t('settings.changed', { count: changed.length })}</span>
                    <Button isSecondary color='grey' className='valh-text' onClick={() => setTurned([])}>{t('discard')}</Button>
                    <Button onClick={() => setReview(true)}>{t('review')}</Button>
                </div>
            )}
            <Take which={which} state={data.state} onClose={() => setWhich(null)} />
            <Change open={review} title={t('mods.ask')} go={t('save')} state={data.state} run={(api, how) => api.send('put', 'mods', { ...how, ids: changed })} onClose={() => setReview(false)} onDone={() => setTurned([])}>
                <ul className='valh-list valh-scroll'>{data.mods.filter((one) => changed.includes(one.id)).map((one) => <li key={one.id}><span><Name>{plain(one.name)}</Name></span><strong>{t(one.on ? 'off' : 'on')}</strong></li>)}</ul>
                <p>{t('mods.ask_about')}</p>
            </Change>
            {/* A new mod lies beside the others until the next start; only one that takes the place of another needs the game to stop. */}
            <Change open={file !== null} title={t('mods.take_ask')} go={t('mods.take')} state={replace ? data.state : 'offline'} run={(api, how) => api.send('post', 'mods/take', { ...how, file, replace })} onClose={() => setFile(null)}>
                <p><Name>{file}</Name></p>
                <Quiet>{t('mods.take_about')}</Quiet>
                <Switch checked={replace} onChange={setReplace} label={t('mods.replace')} />
            </Change>
            <Change open={drop !== null} title={t('mods.drop_ask')} go={t('delete')} state={drop?.on ? data.state : 'offline'} run={(api, how) => api.send('post', 'mods/drop', { ...how, id: drop!.id })} onClose={() => setDrop(null)}>
                <p><Name>{drop && plain(drop.name)}</Name></p>
                <Quiet>{t('mods.drop_about')}</Quiet>
            </Change>
            <Ask open={last !== null} danger title={t(last?.act === 'clear' ? 'mods.clear_ask' : 'mods.forget_ask')} go={t('delete')} pending={gone.isPending} error={gone.error} onClose={() => setLast(null)} onGo={() => gone.mutate(last!)}>
                <p><Name>{last?.name}</Name></p>
                <Quiet>{t('mods.forget_about')}</Quiet>
            </Ask>
        </div>
    );
}
