import { Button, toast } from '@pterodactyl/sdk';
import { useRef, useState, type ReactNode } from 'react';
import { refuse, upload, useApi, type Arrival } from './api';
import { Name, Quiet, Row } from './ui';
import { ago, listed, size, useWords } from './words';

/** Files that wait in our folder, and the way to send some there. */
export function Arrivals({ what, list, folder, children }: { what: 'worlds' | 'mods'; list: Arrival[]; folder: string; children: (one: Arrival) => ReactNode }) {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const input = useRef<HTMLInputElement>(null);
    const [percent, setPercent] = useState<number | null>(null);
    const [error, setError] = useState<unknown>(null);
    const ends = what === 'worlds' ? /\.(zip|db|fwl)$/i : /\.zip$/i;
    const send = async (files: File[]) => {
        setError(null);
        setPercent(0);
        try {
            if (!files.every((file) => ends.test(file.name))) throw refuse(what === 'worlds' ? 'world_kind' : 'archive_kind');
            for (const [n, file] of files.entries()) await upload(api, what, file, (now) => setPercent(Math.round((100 * n + now) / files.length)));
            toast.success(t('arrivals.there'));
        } catch (problem) {
            setError(problem);
        }
        await api.renew();
        setPercent(null);
        if (input.current) input.current.value = '';
    };
    return (
        <>
            {list.length > 0 && <ul className='valh-rows'>{list.map((one) => <Row key={one.name} tone={one.kind === 'half' ? 'warn' : undefined} title={<Name>{one.name}</Name>} about={<>{listed([size(one.size, locale), ago(one.changed, locale)], locale)}{one.kind === 'half' && <><br />{t('arrivals.half')}</>}</>}>{children(one)}</Row>)}</ul>}
            <input ref={input} type='file' hidden multiple={what === 'worlds'} accept={what === 'worlds' ? '.zip,.db,.fwl' : '.zip'} onChange={(event) => event.target.files?.length && void send([...event.target.files])} />
            {percent === null ? <Button isSecondary color='grey' className='valh-text' onClick={() => input.current?.click()}>{t('arrivals.upload')}</Button> : <div className='valh-moving'><Quiet>{t('arrivals.sending', { percent })}</Quiet><progress max={100} value={percent} aria-label={t('arrivals.upload')} /></div>}
            {!!error && <p role='alert' className='valh-wrong'>{problem(error)}</p>}
            <Quiet>{t('arrivals.sftp', { folder })}</Quiet>
        </>
    );
}
