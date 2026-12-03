# How to contribute to AgentJ

## General rules

- Check for duplicates in existing public PRs and issues
- Verify your changes manually to make sure they work as expected
- Limit your pull requests to 5 open at a time per contributor

## Submit an idea

If you have an idea to improve AgentJ, please open [an issue on GitHub](https://github.com/Probesys/agentj/issues) (select the “Feature request” template) so we can discuss the problem you want to solve.

Please note that we will most likely reject a pull request implementing a feature that we haven’t discussed beforehand.
This is because a feature always interacts with other features.
Introducing one properly requires a good understanding of the existing features and of the code base.
It can also conflict with what we are currently working on.

Even a small contribution can require a lot of time to review, to comment on and to maintain.
So make sure we will accept it before you start coding!

## Report a bug

If you find a bug, we would really appreciate it if you reported it to us.
Please open [an issue on GitHub](https://github.com/Probesys/agentj/issues) (select the “Bug report” template).

If the bug has a security impact, please don’t open a public issue: report it through [our contact page](https://probesys.coop/contact) instead.
If applicable, please include in your report which AI tool was used (such security issues are pretty much _not_ secret).

## Fix a bug

If you find a bug and know how to fix it, you’re welcome to open a pull request.

However, if your fix is quite significant (more than ~100 changed lines), please contact us first (see “Report a bug”) to make sure you’re on the right track.

Before opening a pull request:

- set up [the development environment](/docs/developers/install.md);
- make sure the linters pass with `make lint`;
- make sure the tests pass with `make test`, and add a test if it makes sense;
- prefix your commit messages as in the Git history (`fix:`, `feat:`, `docs:`, etc.);
- fill in the pull request template.

## Improve the documentation

We try to document the main aspects of the project in the [`docs/` folder](/docs).
However, not every part of it is documented.

If some information is missing, don’t hesitate to ask us.
Then, if it makes sense to document it, we would appreciate it if you added it to the documentation by opening a pull request.

## About translations

Translations are often the easiest contributions to make to open source software.
However, our translation pipeline is not ready to handle more translations yet.

We intend to improve how translations are handled to make contributions easier, but it’s not a priority yet.
