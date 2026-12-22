//! Слова общих элементов (окна, выбор цвета, списки, поля ввода) по-русски. Исходный проект свой каталог им
//! не отдаёт, и без этого они остаются английскими. Таблица — `framework_ru.tsv` рядом.

use std::sync::{Arc, OnceLock};

use craft_i18n::I18n;

/// `builder` с русскими словами каркаса; если таблица не читается — как был.
pub(crate) fn words(builder: craft_host::HostBuilder) -> craft_host::HostBuilder {
    static WORDS: OnceLock<Arc<I18n>> = OnceLock::new();
    let i18n = WORDS.get_or_init(|| {
        let (i18n, problems) = I18n::from_owned([("ru".to_owned(), include_str!("framework_ru.tsv").to_owned(), String::new())], &["ru"]);
        for problem in problems {
            log::warn!("{problem}");
        }
        Arc::new(i18n)
    });
    match i18n.from_code("ru") {
        Some(lang) => builder.i18n(Arc::clone(i18n)).lang(lang),
        None => builder,
    }
}
