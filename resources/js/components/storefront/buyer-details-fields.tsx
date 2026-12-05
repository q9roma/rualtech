import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { AddressSuggest } from './address-suggest';

export const emptyBuyerDetails = { first_name: '', last_name: '', contact_phone: '', email: '', company_name: '', inn: '', kpp: '', city: '', line_one: '', postcode: '' };
export type BuyerDetails = typeof emptyBuyerDetails;
type Field = keyof BuyerDetails;
const fields: Record<Field, { label: string; auto: string; max: number; type?: string; pattern?: string; min?: number }> = {
    first_name: { label: 'Имя', auto: 'given-name', max: 100, min: 2 },
    last_name: { label: 'Фамилия', auto: 'family-name', max: 100 },
    contact_phone: { label: 'Телефон', auto: 'tel', max: 30, type: 'tel' },
    email: { label: 'Email', auto: 'email', max: 255, type: 'email' },
    company_name: { label: 'Организация или ИП', auto: 'organization', max: 100 },
    inn: { label: 'ИНН', auto: 'off', max: 12, pattern: '(?:[0-9]{10}|[0-9]{12})' },
    kpp: { label: 'КПП (для организаций)', auto: 'off', max: 9, pattern: '[0-9]{9}' },
    city: { label: 'Город регистрации', auto: 'billing address-level2', max: 100 },
    line_one: { label: 'Юридический адрес', auto: 'billing street-address', max: 255 },
    postcode: { label: 'Почтовый индекс', auto: 'billing postal-code', max: 6, pattern: '[0-9]{6}' },
};
export function BuyerDetailsFields({ group, data, errors, onChange, optional = false, prefix = 'buyer', emailLocked = false, checkoutLayout = false }: { group: 'contacts' | 'company'; data: BuyerDetails; errors: Partial<Record<Field, string>>; onChange: (patch: Partial<BuyerDetails>) => void; optional?: boolean; prefix?: string; emailLocked?: boolean; checkoutLayout?: boolean }) {
    const keys: Field[] = group === 'contacts' ? ['first_name', 'last_name', 'contact_phone', 'email'] : checkoutLayout ? ['company_name', 'inn', 'kpp', 'city', 'postcode', 'line_one'] : ['company_name', 'inn', 'kpp', 'city', 'line_one', 'postcode'];
    return <>{keys.map(key => {
        const spec = fields[key], id = `${prefix}-${key}`, error = errors[key];
        return <div className="checkout-field" key={key}><Label htmlFor={id}>{spec.label}{key === 'kpp' && !optional && <span> · необязательно</span>}</Label>
            {key === 'city' || key === 'line_one' ? <AddressSuggest required={!optional} id={id} value={data[key]} cities={key === 'city'} city={data.city} invalid={!!error} onChange={value => onChange({ [key]: value })} onSelect={item => onChange({ [key]: key === 'city' ? item.city : item.street, ...(item.city ? { city: item.city } : {}), ...(/^[0-9]{6}$/.test(item.postcode) ? { postcode: item.postcode } : {}) })} /> : <Input disabled={emailLocked && key === 'email'} id={id} name={key} value={data[key]} onChange={event => onChange({ [key]: event.target.value })} autoComplete={spec.auto} type={spec.type ?? 'text'} required={!optional && key !== 'kpp'} maxLength={spec.max} minLength={spec.min} pattern={spec.pattern} inputMode={spec.pattern ? 'numeric' : undefined} aria-invalid={!!error} aria-describedby={error ? `${id}-error` : undefined} />}
            {error && <p id={`${id}-error`} role="alert" className="text-sm text-destructive">{error}</p>}
        </div>;
    })}</>;
}
