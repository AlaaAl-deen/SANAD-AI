<?php

namespace App\Modules\Telegram\Application;

final class TelegramMessageFormatter
{
    public function welcome(): string
    {
        return "مرحباً بك في سند للرعاية الصحية.\nاختر الخدمة التي تريدها:";
    }

    public function unlinkedOnboarding(): string
    {
        return "مرحباً بك في بوت سند للرعاية الصحية.\nأنشئ حساباً في منصة سند، ثم افتح صفحة الملف الشخصي وابدأ ربط تيليجرام. يمكنك فتح رابط الربط من الصفحة لإتمام الربط تلقائياً، أو إدخال رمز التحقق المكوّن من ستة أرقام يدوياً هنا.";
    }

    public function unlinkedOnboardingKeyboard(): array
    {
        return ['inline_keyboard' => [[['text' => '🔢 إدخال رمز الربط يدوياً', 'callback_data' => 'link_manual']]]];
    }

    public function manualLinkPrompt(): string
    {
        return 'من صفحة الملف الشخصي في منصة سند، يمكنك فتح رابط الربط لإتمام العملية تلقائياً، أو إنشاء رمز الربط المكوّن من ستة أرقام وإرساله هنا يدوياً.';
    }

    public function manualLinkKeyboard(): array
    {
        return ['inline_keyboard' => [[['text' => '↩️ العودة إلى تعليمات الربط', 'callback_data' => 'link_onboarding']]]];
    }

    public function linkedWelcome(): string
    {
        return 'مرحباً بعودتك إلى بوت سند. اختر من القائمة:';
    }

    public function linkedMainMenu(): array
    {
        return ['inline_keyboard' => [
            [['text' => '👥 اختيار / تغيير المريض', 'callback_data' => 'patients']],
            [['text' => 'ℹ️ عن منصة سند والبوت', 'callback_data' => 'about']],
        ]];
    }

    public function patientWorkspace(string $patientName): array
    {
        return [
            'text' => "مساحة المريض\nالملف المحدد حالياً: ".$patientName,
            'keyboard' => $this->patientWorkspaceKeyboard(),
        ];
    }

    public function patientWorkspaceKeyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '🩸 تسجيل قياس السكر', 'callback_data' => 'glucose'], ['text' => '❤️ تسجيل قياس ضغط الدم', 'callback_data' => 'bp']],
            [['text' => '🤖 المساعد الذكي', 'callback_data' => 'assistant'], ['text' => '📊 التحليلات', 'callback_data' => 'analytics']],
            [['text' => '💊 إدارة الأدوية — قريباً', 'callback_data' => 'medications'], ['text' => '🔔 الإشعارات — قريباً', 'callback_data' => 'notifications']],
            [['text' => '👥 تغيير المريض', 'callback_data' => 'patient_change'], ['text' => '🏠 القائمة الرئيسية', 'callback_data' => 'main_menu']],
        ]];
    }

    public function workspaceBackButton(): array
    {
        return ['text' => '↩️ رجوع لمساحة المريض', 'callback_data' => 'workspace'];
    }

    public function patientChangeButton(): array
    {
        return ['text' => '👥 تغيير المريض', 'callback_data' => 'patient_change'];
    }

    public function mainMenuButton(): array
    {
        return ['text' => '🏠 القائمة الرئيسية', 'callback_data' => 'main_menu'];
    }

    public function about(): string
    {
        return "🌿 سند منصة للرعاية الصحية الأسرية، تهدف إلى تنظيم ومتابعة الرعاية الصحية للأسرة.\n\n"
            ."🤖 الخدمات المتاحة في هذا البوت:\n"
            ."🩸 تسجيل قراءات السكر\n"
            ."❤️ تسجيل قراءات ضغط الدم\n"
            ."💬 المساعد الذكي\n"
            ."📊 التحليلات\n\n"
            ."للبدء:\n"
            ."1. أنشئ حساباً في منصة سند.\n"
            ."2. انتقل إلى صفحة الملف الشخصي.\n"
            ."3. ابدأ تفعيل وربط تيليجرام.\n"
            ."4. افتح رابط الربط من المنصة، أو أدخل رمز OTP المكوّن من ستة أرقام يدوياً.\n"
            ."5. اختر ملف المريض وابدأ باستخدام البوت.";
    }

    public function menu(): array
    {
        return ['inline_keyboard' => [
            [['text' => '🩸 تسجيل قياس السكر', 'callback_data' => 'glucose'], ['text' => '❤️ تسجيل قياس ضغط الدم', 'callback_data' => 'bp']],
            [['text' => '🤖 المساعد الذكي', 'callback_data' => 'assistant'], ['text' => '📊 التحليلات', 'callback_data' => 'analytics']],
            [['text' => '👥 اختيار المريض', 'callback_data' => 'patients']],
            [['text' => '💊 إدارة الأدوية — قريباً', 'callback_data' => 'medications'], ['text' => '🔔 الإشعارات — قريباً', 'callback_data' => 'notifications']],
        ]];
    }

    public function placeholder(string $action): string
    {
        return match ($action) {
            'medications', 'notifications' => 'هذه الخدمة ستتاح في مرحلة لاحقة.',
            'assistant', 'analytics' => 'هذه الميزة ستتاح قريباً.',
            default => 'لم أتعرف على هذا الخيار. استخدم القائمة لاختيار خدمة.',
        };
    }
}
