import { useEffect } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Logo } from '@/components/storefront/logo';

export default function Recovery({ reset }: { reset: boolean }) {
    const { customerAccessStatus } = usePage().props;
    const form = useForm({ email: '', token: '', password: '', password_confirmation: '' });
    useEffect(() => {
        if (!reset) return;
        const values = new URLSearchParams(window.location.hash.slice(1));
        form.setData(data => ({ ...data, email: values.get('email') || '', token: values.get('token') || '' }));
        window.history.replaceState(null, '', window.location.pathname);
    }, [reset]);
    const fields = reset ? ['email', 'password', 'password_confirmation'] as const : ['email'] as const;
    const labels = { email: 'Email', password: 'Новый пароль', password_confirmation: 'Повторите пароль' };
    return <main className="storefront-auth-page"><Head title={reset ? 'Новый пароль' : 'Восстановление доступа'}><meta name="robots" content="noindex, nofollow" /></Head>
        <section className="storefront-auth"><header className="storefront-auth-heading"><Link href="/" aria-label="Алтех — главная"><Logo /></Link><h1>{reset ? 'Новый пароль' : 'Восстановление доступа'}</h1></header>
            {typeof customerAccessStatus === 'string' && <p role="status">{customerAccessStatus}</p>}
            <form className="storefront-auth-form" onSubmit={e => { e.preventDefault(); form.post(reset ? '/reset-password' : '/forgot-password', { onFinish: () => form.reset('password', 'password_confirmation') }); }}>
                {fields.map(field => <div className="space-y-2" key={field}><Label htmlFor={field}>{labels[field]}</Label><Input id={field} required type={field === 'email' ? 'email' : 'password'} autoComplete={field === 'email' ? 'email' : 'new-password'} minLength={field === 'email' ? undefined : 12} maxLength={field === 'email' ? 255 : 128} value={form.data[field]} onChange={e => form.setData(field, e.target.value)} aria-invalid={!!form.errors[field]} aria-describedby={form.errors[field] ? field + '-error' : undefined} />{form.errors[field] && <p role="alert" id={field + '-error'} className="text-sm text-destructive">{form.errors[field]}</p>}</div>)}
                {form.errors.token && <p role="alert" className="text-sm text-destructive">{form.errors.token}</p>}
                <Button className="storefront-auth-submit" disabled={form.processing || (reset && !form.data.token)}>{reset ? 'Сохранить пароль' : 'Получить ссылку'}</Button>
            </form>
            <Link className="storefront-auth-back" href={reset ? '/forgot-password' : '/login'}>{reset ? 'Запросить новую ссылку' : 'Вернуться ко входу'}</Link>
        </section>
    </main>;
}
