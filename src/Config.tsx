import { Button, Card, Input, Select, Switch, toast, useNavigationBlocker, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { sure } from './address';
import { useChange, useRead, type CfgRow, type Config as Data } from './api';
import { Ask, Dot, Name, Pending, Quiet, Small } from './ui';
import { exactly, useWords } from './words';

const wrong = (row: CfgRow, value: string) =>
    row.kind === 'whole' || row.kind === 'number' ? !(row.kind === 'whole' ? /^-?\d{1,18}$/ : /^-?\d{1,15}(\.\d{1,10})?$/).test(value) || (row.min !== null && Number(value) < row.min) || (row.max !== null && Number(value) > row.max) : /[\n\r]/.test(value);

function Field({ row, value, disabled, onChange }: { row: CfgRow; value: string; disabled: boolean; onChange: (value: string) => void }) {
    const { t } = useWords();
    const id = `valh-cfg-${row.id}`;
    const on = value.toLowerCase() === 'true';
    if (row.kind === 'switch') return <Switch checked={on} disabled={disabled} onChange={(next) => onChange(String(next))} label={t(on ? 'on' : 'off')} />;
    if (row.kind === 'choice') return <Select id={id} disabled={disabled} value={value} onChange={(next) => onChange(String(next))} options={row.choices.map((one) => ({ value: one, label: one }))} />;
    const number = row.kind === 'whole' || row.kind === 'number';
    return <Input id={id} dir={number ? 'ltr' : 'auto'} inputMode={number ? 'decimal' : undefined} type={row.kind === 'secret' ? 'password' : 'text'} autoComplete='off' placeholder={row.kind === 'secret' && row.set ? t('settings.secret_set') : undefined} disabled={disabled} aria-invalid={wrong(row, value)} value={value} onChange={(event) => onChange(event.target.value)} />;
}

/** The settings of one mod as a form. */
export function Config({ file, onClose }: { file: string; onClose: () => void }) {
    const { t, locale } = useWords();
    const writes = [useServerPermission('file.create'), useServerPermission('file.update')].every(Boolean);
    const query = useRead<Data>('config', 'mods/config', { params: { file } });
    const [values, setValues] = useState<Record<number, string>>({});
    const [search, setSearch] = useState('');
    const [list, setList] = useState(false);
    const [back, setBack] = useState<string | null>(null);
    const data = query.data;
    const changed = data?.rows.filter((row) => row.id in values) ?? [];
    useNavigationBlocker(() => changed.length > 0, { confirm: sure(t('leave_page')) });
    const said = () => { toast.success(t(data!.state === 'offline' ? 'saved' : 'config.later')); setValues({}); setBack(null); };
    const save = useChange((api) => api.send('post', 'mods/config', { file, mark: data!.mark, values }), said);
    const undo = useChange((api) => api.send('post', 'mods/config', { file, mark: data!.mark, back }), said);
    const { problem } = useWords();
    const leave = () => (changed.length === 0 || window.confirm(t('leave_page'))) && onClose();
    if (!data) return <div className='valh-stack'><Small onClick={onClose}>{t('config.close')}</Small><Pending error={query.error} again={query.refetch} /></div>;
    const wanted = search.trim().toLocaleLowerCase();
    const rows = data.rows.filter((row) => !wanted || `${row.section} ${row.key} ${row.about}`.toLocaleLowerCase().includes(wanted));
    const sections = [...new Set(rows.map((row) => row.section))];
    const now = (row: CfgRow) => values[row.id] ?? row.value ?? '';
    const set = (row: CfgRow, value: string) => setValues((old) => (value === (row.value ?? '') ? Object.fromEntries(Object.entries(old).filter(([key]) => Number(key) !== row.id)) : { ...old, [row.id]: value }));
    return (
        <div className='valh-stack'>
            <div className='valh-row'>
                <h3 className='valh-grow valh-title'><bdi dir='ltr'>{data.file}</bdi></h3>
                {data.before.length > 0 && writes && <Small onClick={() => { undo.reset(); setList(true); }}>{t('settings.back')}</Small>}
                <Small onClick={leave}>{t('config.close')}</Small>
            </div>
            <Quiet>{t('config.about')}</Quiet>
            {data.rows.length > 8 && <Input type='search' aria-label={t('config.search')} placeholder={t('config.search')} value={search} onChange={(event) => setSearch(event.target.value)} />}
            {rows.length === 0 && <Quiet>{t(data.rows.length ? 'config.no_match' : 'config.empty')}</Quiet>}
            {sections.map((section) => (
                <Card key={section} title={section || t('config.top')}>
                    <div className='valh-fields'>
                        {rows.filter((row) => row.section === section).map((row) => (
                            <div key={row.id} className='valh-field'>
                                <div className='valh-about'>
                                    <label id={`valh-cfg-${row.id}-label`} htmlFor={`valh-cfg-${row.id}`}>{changed.includes(row) && <Dot tone='warn' />}<Name>{row.key}</Name></label>
                                    {row.about && <Quiet><Name>{row.about}</Name></Quiet>}
                                    {row.min !== null && row.max !== null && <Quiet>{t('config.range', { min: row.min, max: row.max })}</Quiet>}
                                    {row.some && <Quiet>{t('config.some', { name: row.some })}</Quiet>}
                                    {row.usual !== null && row.usual !== '' && row.usual !== row.value && <Quiet>{t('config.usual', { name: row.usual })}</Quiet>}
                                </div>
                                <div className='valh-control'><Field row={row} value={now(row)} disabled={!writes} onChange={(value) => set(row, value)} /></div>
                            </div>
                        ))}
                    </div>
                </Card>
            ))}
            {changed.length > 0 && (
                <div className='valh-save'>
                    <span>{t('settings.changed', { count: changed.length })}</span>
                    {!!save.error && <p role='alert' className='valh-wrong'>{problem(save.error)}</p>}
                    <Button isSecondary color='grey' className='valh-text' onClick={() => { save.reset(); setValues({}); }}>{t('discard')}</Button>
                    <Button disabled={changed.some((row) => wrong(row, now(row)))} isLoading={save.isPending} onClick={() => save.mutate()}>{t('save')}</Button>
                </div>
            )}
            <Ask open={list} title={t('settings.back')} go={t('job.close')} onClose={() => setList(false)} onGo={() => setList(false)}>
                <Quiet>{t('config.back_about')}</Quiet>
                <ul className='valh-list valh-scroll'>
                    {data.before.map((one) => <li key={one.id}><span>{exactly(one.at, locale)}</span><Small onClick={() => { setList(false); setBack(one.id); }}>{t('worlds.bring')}</Small></li>)}
                </ul>
            </Ask>
            <Ask open={back !== null} title={t('settings.back')} go={t('settings.back_go')} pending={undo.isPending} error={undo.error} onClose={() => setBack(null)} onGo={() => undo.mutate()}>
                <p>{t('config.back_to', { time: exactly(data.before.find((one) => one.id === back)?.at ?? new Date().toISOString(), locale) })}</p>
            </Ask>
        </div>
    );
}
