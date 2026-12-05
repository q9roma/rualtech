import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { LoaderCircle } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogTrigger } from '@/components/ui/dialog';
import { BuyerDetailsFields, emptyBuyerDetails, type BuyerDetails } from './buyer-details-fields';

type DetailsResponse = { profile: BuyerDetails; buyer: { name: string; email: string } };
export function ProfileDetails({ email, onSaved, onOpenChange }: { email: string; onOpenChange?: (open: boolean) => void; onSaved: (buyer: DetailsResponse['buyer']) => void }) {
    const [open, setOpenState] = useState(false);
    const setOpen = (value: boolean) => { setOpenState(value); onOpenChange?.(value); };
    return <Dialog open={open} onOpenChange={setOpen}>
        <DialogTrigger asChild><button type="button" className="profile-tile"><span className="profile-media"><img src="/images/profile/user.svg" alt="" /></span><span className="profile-copy"><span className="profile-label">Мои данные</span><span className="profile-muted profile-ellipsis" title={email}>{email}</span></span></button></DialogTrigger>
        {open && <ProfileDetailsEditor onBack={() => setOpen(false)} onSaved={onSaved} />}
    </Dialog>;
}
function ProfileDetailsEditor({ onBack, onSaved }: { onBack: () => void; onSaved: (buyer: DetailsResponse['buyer']) => void }) {
    const [data, setData] = useState<BuyerDetails>(emptyBuyerDetails);
    const [loaded, setLoaded] = useState(false);
    const [saving, setSaving] = useState(false);
    const [message, setMessage] = useState('');
    const [failure, setFailure] = useState('');
    const [errors, setErrors] = useState<Partial<Record<keyof BuyerDetails, string>>>({});
    const [attempt, setAttempt] = useState(0);
    const form = useRef<HTMLFormElement>(null);
    useEffect(() => {
        const abort = new AbortController();
        setFailure('');
        axios.get<DetailsResponse>('/account/profile', { signal: abort.signal, headers: { Accept: 'application/json', 'Cache-Control': 'no-cache' } })
            .then(({ data: result }) => { setData(result.profile); setLoaded(true); })
            .catch(error => { if (!axios.isCancel(error)) setFailure('Не удалось загрузить данные. Попробуйте ещё раз.'); });
        return () => abort.abort();
    }, [attempt]);
    return <DialogContent className="profile-details-modal" onInteractOutside={event => { if (saving) event.preventDefault(); }} onEscapeKeyDown={event => { if (saving) event.preventDefault(); }} showCloseButton={!saving}>
        <DialogHeader><DialogTitle>Мои данные</DialogTitle><DialogDescription>Контакты и реквизиты для следующих заказов. </DialogDescription></DialogHeader>
        {!loaded && !failure && <div className="profile-details-loading" role="status"><LoaderCircle className="profile-spinner" size={24} aria-hidden="true" /><span className="sr-only">Загружаем данные</span></div>}
        {failure && <p role="alert" className="profile-error">{failure}</p>}
        {!loaded && failure && <Button variant="outline" onClick={() => setAttempt(value => value + 1)}>Повторить</Button>}
        {loaded && <form ref={form} onSubmit={async event => {
            event.preventDefault(); if (saving) return;
            setSaving(true); setMessage(''); setFailure(''); setErrors({});
            try {
                const { email: _loginEmail, ...editable } = data;
                const response = await axios.put<DetailsResponse>('/account/profile', editable, { headers: { Accept: 'application/json' } });
                setData(response.data.profile); onSaved(response.data.buyer); setMessage('Данные сохранены. Они подставятся при следующем оформлении заказа.');
            } catch (error) {
                if (axios.isAxiosError(error) && error.response?.status === 422) {
                    const details = error.response.data.errors as Record<string, string[]>;
                    setErrors(Object.fromEntries(Object.entries(details).map(([key, messages]) => [key, messages[0]])));
                    requestAnimationFrame(() => form.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus());
                } else setFailure('Не удалось сохранить данные. Проверьте соединение и повторите попытку.');
            } finally { setSaving(false); }
        }}>
            <fieldset disabled={saving}><section><h3>Контакты</h3><div className="profile-details-fields"><BuyerDetailsFields group="contacts" emailLocked data={data} errors={errors} optional prefix="profile" onChange={patch => { setData(value => ({ ...value, ...patch })); setMessage(''); }} /></div></section>
                <section><h3>Компания</h3><div className="profile-details-fields"><BuyerDetailsFields group="company" data={data} errors={errors} optional prefix="profile" onChange={patch => { setData(value => ({ ...value, ...patch })); setMessage(''); }} /></div></section>
            </fieldset>
            <details className="profile-muted"><summary>Об адресных подсказках</summary><p>Адресные данные © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noreferrer">OpenStreetMap</a>, поиск Photon. Адрес можно ввести вручную.</p></details>
            {message && <p role="status" className="profile-details-success">{message}</p>}
            <div className="profile-details-actions"><Button type="button" variant="outline" onClick={onBack} disabled={saving}>Назад</Button><Button type="submit" disabled={saving}>{saving ? 'Сохраняем…' : 'Сохранить'}</Button></div>
        </form>}
    </DialogContent>;
}
