<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Course extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    /**
     * Every kind of programme the school may offer, in the order a prospectus
     * would list them: shortest and least prerequisite first.
     *
     * One list, read by the validator, the Programs form, the Assign Program
     * dropdown and every badge. It used to be four separate literals plus a
     * database enum, which is five places to edit and five chances to forget
     * one - and the enum made each new category a schema change on a table read
     * by most of the academic screens.
     *
     * Only one of these carries a rule: see Graduate::hasUndergraduateDegree().
     * The rest are descriptive, and a student picks among them freely.
     */
    public static function levels()
    {
        return [
            'vocational'    => 'academics.vocational',
            'associate'     => 'academics.associate',
            'undergraduate' => 'academics.undergraduate',
            'graduate'      => 'academics.graduate',
        ];
    }

    public static function levelKeys()
    {
        return array_keys(self::levels());
    }

    /**
     * The translated name of this programme's category.
     *
     * Falls back to the stored value so a row written before a category was
     * renamed, or by a migration, still reads as something rather than blank.
     */
    public function levelLabel()
    {
        $levels = self::levels();

        return isset($levels[$this->level]) ? __($levels[$this->level]) : (string) $this->level;
    }

    /**
     * Every program a person may actually pick.
     *
     * basicEdProgram() keeps one hidden row per basic-education deployment, so that
     * curriculum entries have a course to point at and stay out of the subject catalog.
     * It was only ever hidden by the Program screens being off the sidebar in that mode -
     * switch a deployment back to tertiary and the placeholder turned up in every Program
     * dropdown as though it were a real degree. It is internal, so it is excluded here
     * rather than wherever it happened to show; find() still resolves it, which is what
     * a basic-education student's own billing needs.
     */
    public function scopeSelectable($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('course_code')->orWhere('course_code', '!=', '__BASIC_ED__');
        });
    }

    public function school()
    {
        return $this->belongsTo('App\SmSchool', 'school_id', 'id');
    }

    public function subjects()
    {
        return $this->hasMany('App\SmSubject', 'course_id', 'id');
    }

    public function students()
    {
        return $this->hasMany('App\SmStudent', 'course_id', 'id');
    }
}
