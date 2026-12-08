<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->unsignedBigInteger('forma_origem_id')->nullable();
            $table->index('forma_origem_id', 'formas_pagamento_origem_idx');
            $table->foreign('forma_origem_id', 'formas_pagamento_origem_fk')->references('id')->on('formas_pagamento');
        });
    }

    public function down(): void
    {
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->dropIndex('formas_pagamento_origem_idx');
            $table->dropForeign('formas_pagamento_origem_fk');
            $table->dropColumn('forma_origem_id');
        });
    }
};
