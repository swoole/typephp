tp_statement:
      X_AWAIT tp_results semi                  { $$ = Await_[$2]; }
;

tp_results:
      plain_variable                           { init($1); }
    | tp_results ',' plain_variable            { push($1, $3); }
;
