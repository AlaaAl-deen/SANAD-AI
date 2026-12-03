"""Deterministic replies for clear, standalone Arabic social messages."""
from __future__ import annotations

import re
import unicodedata


def _key(text: str) -> str:
    text = unicodedata.normalize("NFKC", text).strip().lower()
    text = re.sub(r"[؟?!.,،؛:ـ\s]+", " ", text)
    text = re.sub(r"[ًٌٍَُِّْٰ]", "", text)
    return text.strip()


_REPLIES = {
    "السلام عليكم": "وعليكم السلام ورحمة الله وبركاته",
    "مرحبا": "مرحباً بك، كيف يمكنني مساعدتك؟",
    "اهلا": "أهلاً بك، كيف يمكنني مساعدتك؟",
    "صباح الخير": "صباح النور",
    "مساء الخير": "مساء النور",
    "كيف حالك": "أنا بخير، شكراً لك. كيف يمكنني مساعدتك؟",
    "كيفك": "أنا بخير، شكراً لك. كيف يمكنني مساعدتك؟",
    "شكرا لك": "العفو، يسعدني مساعدتك",
    "شكرا": "العفو، يسعدني مساعدتك",
    "بارك الله فيك": "وفيك بارك الله",
    "مع السلامة": "في أمان الله",
    "الى اللقاء": "إلى اللقاء، في أمان الله",
}


def standalone_social_reply(message: str) -> str | None:
    """Only consume an entire message matching a known social expression."""
    return _REPLIES.get(_key(message))
