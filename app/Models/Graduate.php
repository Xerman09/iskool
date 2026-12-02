<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Graduate extends Model
{
    use HasFactory;

    protected $fillable = [];
    
    protected static function newFactory()
    {
        return \Modules\Alumni\Database\factories\GraduateFactory::new();
    }

    public function course()
    {
        return $this->belongsTo('App\Course', 'course_id', 'id')->withDefault();
    }

    /**
     * Whether this student holds a completed bachelor's degree.
     *
     * The one rule the programme categories carry: a graduate or masteral
     * programme is closed until an undergraduate one has actually been finished.
     * Vocational and associate programmes carry no such rule - a student picks
     * among those freely - so the question is specifically about undergraduate,
     * not about having graduated from anything.
     *
     * Asked of the graduation record rather than of the student's present
     * programme, which is what it used to be. A student who finishes a bachelor's
     * and then takes a short vocational course still holds the degree, and a
     * student who finishes a certificate and then enrols in a bachelor's does
     * not yet - and the old inference answered both backwards.
     *
     * A graduation with no programme recorded does not count. Treating unknown
     * as a degree would open the gate on the strength of missing data.
     */
    public static function hasUndergraduateDegree($studentId)
    {
        return self::where('student_id', $studentId)
            ->whereNotNull('course_id')
            ->whereHas('course', function ($q) {
                $q->where('level', 'undergraduate');
            })
            ->exists();
    }

    /**
     * The same question for many students at once, as the ids that qualify.
     *
     * The Assign Program screen needs it per row to decide which options to
     * offer, and asking once per student would be a query per row.
     */
    public static function undergraduateDegreeHolders($studentIds)
    {
        return self::whereIn('student_id', $studentIds)
            ->whereNotNull('course_id')
            ->whereHas('course', function ($q) {
                $q->where('level', 'undergraduate');
            })
            ->distinct()
            ->pluck('student_id');
    }
    public function student()
    {
        return $this->belongsTo('App\SmStudent', 'student_id', 'id')->withDefault();
    }

    public function unSession()
    {
        return $this->belongsTo('Modules\University\Entities\UnSession', 'un_session_id', 'id')->withDefault();
    }
    public function unFaculty()
    {
        return $this->belongsTo('Modules\University\Entities\UnFaculty', 'un_faculty_id', 'id')->withDefault();
    }
    public function unDepartment()
    {
        return $this->belongsTo('Modules\University\Entities\UnDepartment', 'un_department_id', 'id')->withDefault();
    }

    public function unAlumni()
    {
        return $this->hasOne('Modules\Alumni\Entities\Alumni','un_graduate_id');
    }

    public function graduateStudentDetail()
    {
        return $this->hasOne('Modules\Alumni\Entities\GraduateStudentDetail','graduate_id');
    }
    #sm_record_table
    public function section()
    {
        return $this->belongsTo('App\SmSection', 'section_id', 'id')->withDefault();
    }

    public function smClass()
    {
        return $this->belongsTo('App\SmClass', 'class_id', 'id')->withDefault();
    }
}
