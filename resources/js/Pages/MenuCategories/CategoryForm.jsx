import CategoryReferenceList from '@/Components/CategoryReferenceList';
import { useTranslation } from '@/lib/i18n';
import { Link } from '@inertiajs/react';

export default function CategoryForm({ title, existingCategories, cuisineOptions, data, setData, errors, processing, onSubmit, submitLabel }) {
    const t = useTranslation();

    return (
        <div className="space-y-5">
            <h1 className="text-2xl font-bold text-gray-900">{title}</h1>
            <div className="grid grid-cols-1 xl:grid-cols-[360px_minmax(0,1fr)] 2xl:grid-cols-[400px_minmax(0,1fr)] gap-5 items-start">
            <div className="min-w-0">

                    <div className="bg-white border border-[#E5DDD0] rounded-xl p-5">
                        <form onSubmit={onSubmit}>
                            <div className="grid grid-cols-[minmax(0,1fr)_100px] gap-4">
                                <div className="min-w-0">
                                    <label htmlFor="name" className="block text-sm font-medium text-gray-700">{t('Name')}</label>
                                    <input
                                        id="name"
                                        type="text"
                                        value={data.name}
                                        onChange={(e) => setData('name', e.target.value)}
                                        required
                                        autoFocus
                                        className="block mt-1 w-full border-gray-300 focus:border-[#8A3330] focus:ring-[#8A3330] rounded-md shadow-sm"
                                    />
                                    {errors.name && <p className="text-sm text-red-600 mt-2">{errors.name}</p>}
                                </div>

                                <div>
                                    <label htmlFor="sort_order" className="block text-sm font-medium text-gray-700">{t('Sort Order')}</label>
                                    <input
                                        id="sort_order"
                                        type="number"
                                        min="0"
                                        value={data.sort_order}
                                        onChange={(e) => setData('sort_order', e.target.value)}
                                        className="block mt-1 w-full border-gray-300 focus:border-[#8A3330] focus:ring-[#8A3330] rounded-md shadow-sm"
                                    />
                                    {errors.sort_order && <p className="text-sm text-red-600 mt-2">{errors.sort_order}</p>}
                                </div>
                            </div>

                            {/* Restaurant menu only: which cuisine its dishes count toward in Reports. */}
                            {cuisineOptions && (
                                <div className="mt-5">
                                    <span className="block text-sm font-medium text-gray-700">{t('Cuisine')}</span>
                                    <div role="radiogroup" aria-label={t('Cuisine')} className="mt-1 grid grid-cols-3 gap-2">
                                        {cuisineOptions.map((option) => {
                                            const selected = data.cuisine === option.value;

                                            return (
                                                <button
                                                    key={option.value}
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={selected}
                                                    onClick={() => setData('cuisine', option.value)}
                                                    className={`rounded-md border px-2 py-2 text-sm font-semibold transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#8A3330] ${selected ? 'border-[#8A3330] bg-[#8A3330] text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-[#8A3330]/50'}`}
                                                >
                                                    {option.label}
                                                </button>
                                            );
                                        })}
                                    </div>
                                    <p className="mt-1.5 text-xs text-gray-500">{t('Reports shows sales by cuisine. Drinks, desserts and the like go under Others.')}</p>
                                    {errors.cuisine && <p className="text-sm text-red-600 mt-2">{errors.cuisine}</p>}
                                </div>
                            )}

                            <div className="mt-5 flex items-center">
                                <input
                                    id="is_active"
                                    type="checkbox"
                                    checked={data.is_active}
                                    onChange={(e) => setData('is_active', e.target.checked)}
                                    className="rounded border-gray-300 text-[#8A3330] shadow-sm focus:ring-[#8A3330]"
                                />
                                <label htmlFor="is_active" className="ms-2 text-sm text-gray-600">{t('Active')}</label>
                            </div>

                            <div className="flex flex-wrap items-center justify-end gap-3 mt-5 border-t border-[#E5DDD0] pt-4">
                                <Link href={route('menu-categories.index')} className="px-3 py-2 text-sm text-gray-600 hover:text-gray-900 rounded-md focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#8A3330]">
                                    {t('Cancel')}
                                </Link>
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="inline-flex items-center justify-center px-4 py-2 bg-[#8A3330] border border-transparent rounded-md font-semibold text-sm text-white hover:bg-[#742927] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#8A3330] transition ease-in-out duration-150 disabled:opacity-70"
                                >
                                    {submitLabel}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <div className="min-w-0">
                    <CategoryReferenceList categories={existingCategories} />
                </div>
            </div>
        </div>
    );
}
