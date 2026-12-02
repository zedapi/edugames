<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EducationCatalogCorrections
{
    /**
     * @var array<string, array{0: string, 1: string, 2: string, 3: array{0: string, 1: string}|null}>
     */
    public const SUBJECT_NAMES = [
        'ona_tili' => ['Uzbek Language', 'Usbekische Sprache', 'Lengua uzbeka', null],
        'oqish_savodxonligi' => ['Reading Literacy', 'Lesekompetenz', 'Competencia lectora', ['Грамотность чтения', 'Читательская грамотность']],
        'adabiyot' => ['Literature', 'Literatur', 'Literatura', null],
        'rus_tili' => ['Russian', 'Russisch', 'Ruso', null],
        'ENGLISH' => ['English', 'Englisch', 'Inglés', ['Ingliz tili', 'Английский язык']],
        'DE_LANG' => ['German', 'Deutsch', 'Alemán', ['Nemis tili (Deutsch)', 'Немецкий язык']],
        'ES_LANG' => ['Spanish', 'Spanisch', 'Español', null],
        'tarixdan_hikoyalar' => ['Stories from History', 'Erzählungen aus der Geschichte', 'Relatos de historia', null],
        'qadimgi_dunyo_tarixi' => ['Ancient History', 'Geschichte der Antike', 'Historia antigua', null],
        'ozbekiston_tarixi' => ['History of Uzbekistan', 'Geschichte Usbekistans', 'Historia de Uzbekistán', null],
        'jahon_tarixi' => ['World History', 'Weltgeschichte', 'Historia universal', null],
        'davlat_huquq' => ['Fundamentals of State and Law', 'Grundlagen von Staat und Recht', 'Fundamentos del Estado y del Derecho', null],
        'tarbiya' => ['Character Education', 'Werteerziehung', 'Educación en valores', null],
        'matematika' => ['Mathematics', 'Mathematik', 'Matemáticas', null],
        'algebra' => ['Algebra', 'Algebra', 'Álgebra', null],
        'geometriya' => ['Geometry', 'Geometrie', 'Geometría', null],
        'informatika' => ['Computer Science and IT', 'Informatik und IT', 'Informática y TI', null],
        'fizika' => ['Physics', 'Physik', 'Física', null],
        'astronomiya' => ['Astronomy', 'Astronomie', 'Astronomía', null],
        'kimyo' => ['Chemistry', 'Chemie', 'Química', null],
        'biologiya' => ['Biology', 'Biologie', 'Biología', null],
        'geografiya' => ['Geography', 'Geografie', 'Geografía', null],
        'iqtisodiy_bilim' => ['Fundamentals of Economics', 'Grundlagen der Wirtschaft', 'Fundamentos de economía', null],
        'tadbirkorlik' => ['Fundamentals of Entrepreneurship', 'Grundlagen des Unternehmertums', 'Fundamentos del emprendimiento', null],
        'tabiiy_fanlar' => ['Science', 'Naturwissenschaften', 'Ciencias naturales', null],
        'musiqa' => ['Music', 'Musik', 'Música', null],
        'tasviriy_sanat' => ['Fine Arts', 'Bildende Kunst', 'Artes plásticas', null],
        'chizmachilik' => ['Technical Drawing', 'Technisches Zeichnen', 'Dibujo técnico', null],
        'texnologiya' => ['Technology', 'Technik', 'Tecnología', null],
    ];

    /**
     * @var array<string, array{0: string, 1: int, 2: string}>
     */
    public const QUARANTINED_TOPICS = [
        'ef89b801-965d-49f9-9e0d-91f2660ab0a6' => ['adabiyot', 5, '1'],
        '01e83a83-0d98-4ed8-a722-19536315554b' => ['ona_tili', 5, '故事動起來'],
        '25197f91-d11d-47fc-bd92-b2c200be8d4e' => ['ona_tili', 5, 'الاستعمال الآمن للانترنت'],
        '7a4fdb93-30a7-469c-b174-eb6ddd86dcca' => ['ona_tili', 11, 'pedagogik kompitentlik'],
        '53ddc9e8-906e-4a5e-870e-e2c57846c052' => ['rus_tili', 3, 'english'],
        'a9147c0d-731f-4923-9736-4ab1123257e0' => ['rus_tili', 6, 'present simple'],
        '90afc099-680c-4373-bbe9-5a474ae381bc' => ['rus_tili', 9, 'present simple'],
        '5fb11f13-fc98-42f5-bc00-7df9643bbde0' => ['rus_tili', 11, 'Урок литературы-основная форма организации учебного процесса'],
        'a05b288e-7e79-4556-95fe-e6cca6a3c9e1' => ['rus_tili', 11, "O'zbekiston shaharlari"],
        '72e1c109-b202-41b6-9fda-ad54f92d5834' => ['ENGLISH', 11, 'See how much your students know about crime with this multiple choice game of crime vocabulary.'],
        '82384ebb-20f5-4f1d-94c0-1e3913cf8767' => ['informatika', 1, 'elekron xavfsizlik'],
    ];

    /**
     * @return array{subject_fields_written: int, subject_codes_missing: int, topics_hidden: int, topics_identity_mismatch: int}
     */
    public function apply(): array
    {
        return [...$this->applySubjectNames(), ...$this->applyTopicQuarantine()];
    }

    /**
     * @return array{subject_fields_written: int, subject_codes_missing: int}
     */
    public function applySubjectNames(): array
    {
        $written = 0;
        $missing = 0;

        if (! Schema::hasTable('education_subjects')) {
            return ['subject_fields_written' => 0, 'subject_codes_missing' => count(self::SUBJECT_NAMES)];
        }

        $columns = array_values(array_filter(
            ['name_en', 'name_de', 'name_es'],
            fn (string $column): bool => Schema::hasColumn('education_subjects', $column),
        ));
        $rows = DB::table('education_subjects')
            ->whereIn('code', array_keys(self::SUBJECT_NAMES))
            ->get(['id', 'code', 'name_ru', ...$columns])
            ->keyBy('code');

        foreach (self::SUBJECT_NAMES as $code => [$en, $de, $es, $ru]) {
            $row = $rows->get($code);

            if ($row === null) {
                $missing++;

                continue;
            }

            $update = [];

            foreach (array_combine(['name_en', 'name_de', 'name_es'], [$en, $de, $es]) as $column => $value) {
                if (in_array($column, $columns, true) && self::blank($row->{$column} ?? null)) {
                    $update[$column] = $value;
                }
            }

            if ($ru !== null && ($row->name_ru ?? null) === $ru[0]) {
                $update['name_ru'] = $ru[1];
            }

            if ($update !== []) {
                DB::table('education_subjects')->where('id', $row->id)->update($update);
                $written += count($update);
            }
        }

        return ['subject_fields_written' => $written, 'subject_codes_missing' => $missing];
    }

    /**
     * @return array{topics_hidden: int, topics_identity_mismatch: int}
     */
    public function applyTopicQuarantine(): array
    {
        $hidden = 0;
        $mismatch = 0;

        if (! Schema::hasTable('education_topics') || ! Schema::hasColumn('education_topics', 'source_uuid')) {
            return ['topics_hidden' => 0, 'topics_identity_mismatch' => 0];
        }

        $rows = DB::table('education_topics as t')
            ->join('education_subjects as s', 's.id', '=', 't.subject_id')
            ->whereNull('t.user_id')
            ->whereIn('t.source_uuid', array_keys(self::QUARANTINED_TOPICS))
            ->get(['t.id', 't.source_uuid', 't.grade_number', 't.name', 't.is_active', 's.code']);

        foreach ($rows as $row) {
            [$code, $grade, $name] = self::QUARANTINED_TOPICS[$row->source_uuid];

            if ($row->code !== $code || (int) $row->grade_number !== $grade || $row->name !== $name) {
                $mismatch++;

                continue;
            }

            if ((bool) $row->is_active) {
                DB::table('education_topics')->where('id', $row->id)->update(['is_active' => false]);
                $hidden++;
            }
        }

        return ['topics_hidden' => $hidden, 'topics_identity_mismatch' => $mismatch];
    }

    private static function blank(mixed $value): bool
    {
        return ! is_string($value) || trim($value) === '';
    }
}
