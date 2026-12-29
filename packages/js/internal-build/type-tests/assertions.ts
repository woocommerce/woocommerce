// Exact equality also catches inferred any.
export type Equal< Actual, Expected > =
	( < Candidate >() => Candidate extends Actual ? 1 : 2 ) extends <
		Candidate,
	>() => Candidate extends Expected ? 1 : 2
		? true
		: false;

export type Expect< Result extends true > = Result;
